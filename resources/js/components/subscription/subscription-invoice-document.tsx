export type SubscriptionInvoiceLayout = {
    heading: string;
    document_kind: string;
    invoice_number: string;
    invoice_date: string;
    payment_due: string;
    amount_due: string;
    footer_label: string;
    supplier: {
        legal_name: string;
        gstin_line: string | null;
        address_lines: string[];
        phone: string | null;
        website: string | null;
    };
    customer: {
        name_line: string;
        contact_person: string | null;
        address_lines: string[];
        phone: string | null;
        email: string | null;
    };
    items: {
        title: string;
        subtitle: string | null;
        sac: string;
        includes: string[];
        validity: string | null;
        quantity: string;
        price: string;
        amount: string;
    }[];
    totals: {
        label: string;
        amount: string;
        emphasis: boolean;
    }[];
    payments: {
        label: string;
        amount: string;
    }[];
    notes_terms: string | null;
    bank: {
        legal_name_pan: string;
        account_line: string;
        bank_name: string | null;
    } | null;
    credit_note_reason: string | null;
};

type Props = {
    layout: SubscriptionInvoiceLayout;
    logoDataUri?: string | null;
};

function InvoiceHeader({
    layout,
    logoDataUri,
}: {
    layout: SubscriptionInvoiceLayout;
    logoDataUri?: string | null;
}) {
    return (
        <div className="flex items-start justify-between gap-6">
            <div>
                {logoDataUri ? (
                    <img
                        src={logoDataUri}
                        alt="Supplier Logo"
                        className="max-h-[72px] max-w-[180px] object-contain"
                    />
                ) : null}
            </div>
            <div className="text-right text-[13px] leading-5 text-zinc-800">
                <h2 className="mb-4 text-[34px] font-normal tracking-wide">
                    {layout.heading}
                </h2>
                {layout.supplier.legal_name ? (
                    <p className="font-bold">{layout.supplier.legal_name}</p>
                ) : null}
                {layout.supplier.gstin_line ? (
                    <p>{layout.supplier.gstin_line}</p>
                ) : null}
                {layout.supplier.address_lines.map((line, index) => (
                    <p key={`supplier-${index}`}>{line}</p>
                ))}
                {layout.supplier.phone ? (
                    <p className="mt-2.5">{layout.supplier.phone}</p>
                ) : null}
                {layout.supplier.website ? (
                    <p>{layout.supplier.website}</p>
                ) : null}
            </div>
        </div>
    );
}

function InvoiceFooter({
    page,
    footerLabel,
}: {
    page: number;
    footerLabel: string;
}) {
    return (
        <p className="mt-auto pt-10 text-center text-xs text-zinc-400">
            Page {page} of 2 for {footerLabel}
        </p>
    );
}

export function SubscriptionInvoiceDocument({ layout, logoDataUri }: Props) {
    return (
        <div
            className="overflow-x-auto"
            data-testid="subscription-invoice-document"
        >
            <article className="mx-auto min-h-[980px] w-full max-w-[210mm] bg-white px-8 py-10 text-[13px] text-zinc-800 shadow-sm ring-1 ring-zinc-200">
                <InvoiceHeader layout={layout} logoDataUri={logoDataUri} />
                <hr className="my-4 border-zinc-300" />

                <div className="flex flex-col gap-6 sm:flex-row sm:justify-between">
                    <div className="sm:w-[52%]">
                        <p className="text-[11px] tracking-[0.08em] text-zinc-400">
                            BILL TO
                        </p>
                        <p className="mt-1 font-bold">
                            {layout.customer.name_line}
                        </p>
                        {layout.customer.contact_person ? (
                            <p>{layout.customer.contact_person}</p>
                        ) : null}
                        {layout.customer.address_lines.map((line, index) => (
                            <p key={`customer-${index}`}>{line}</p>
                        ))}
                        {layout.customer.phone ? (
                            <p className="mt-2.5">{layout.customer.phone}</p>
                        ) : null}
                        {layout.customer.email ? (
                            <p>{layout.customer.email}</p>
                        ) : null}
                    </div>
                    <div className="sm:w-[42%]">
                        <table className="w-full text-sm">
                            <tbody>
                                <tr>
                                    <td className="py-1 pr-3 text-right font-bold whitespace-nowrap">
                                        Invoice Number:
                                    </td>
                                    <td className="py-1 text-right whitespace-nowrap">
                                        {layout.invoice_number}
                                    </td>
                                </tr>
                                <tr>
                                    <td className="py-1 pr-3 text-right font-bold whitespace-nowrap">
                                        Invoice Date:
                                    </td>
                                    <td className="py-1 text-right">
                                        {layout.invoice_date}
                                    </td>
                                </tr>
                                <tr>
                                    <td className="py-1 pr-3 text-right font-bold whitespace-nowrap">
                                        Payment Due:
                                    </td>
                                    <td className="py-1 text-right">
                                        {layout.payment_due}
                                    </td>
                                </tr>
                                <tr className="bg-zinc-200 font-bold">
                                    <td className="px-2 py-1.5 text-right whitespace-nowrap">
                                        Amount Due (INR):
                                    </td>
                                    <td className="px-2 py-1.5 text-right">
                                        {layout.amount_due}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div className="mt-5 overflow-x-auto">
                    <table className="w-full border-collapse text-left">
                        <thead>
                            <tr className="bg-zinc-700 text-white">
                                <th className="px-2.5 py-2 font-bold">Items</th>
                                <th className="px-2.5 py-2 text-right font-bold">
                                    Quantity
                                </th>
                                <th className="px-2.5 py-2 text-right font-bold">
                                    Price
                                </th>
                                <th className="px-2.5 py-2 text-right font-bold">
                                    Amount
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {layout.items.map((item, index) => (
                                <tr
                                    key={`${item.title}-${index}`}
                                    className="border-b border-zinc-300 align-top"
                                >
                                    <td className="px-2.5 py-3">
                                        <p className="font-bold">
                                            {item.title}
                                        </p>
                                        {item.subtitle ? (
                                            <p>{item.subtitle}</p>
                                        ) : null}
                                        {item.sac ? (
                                            <p className="text-zinc-600">
                                                SAC {item.sac}
                                            </p>
                                        ) : null}
                                        {item.includes.length > 0 ? (
                                            <div className="mt-2">
                                                <p>Includes:</p>
                                                {item.includes.map(
                                                    (include) => (
                                                        <p key={include}>
                                                            {include}
                                                        </p>
                                                    ),
                                                )}
                                            </div>
                                        ) : null}
                                        {item.validity ? (
                                            <p className="mt-2">
                                                {item.validity}
                                            </p>
                                        ) : null}
                                    </td>
                                    <td className="px-2.5 py-3 text-right whitespace-nowrap">
                                        {item.quantity}
                                    </td>
                                    <td className="px-2.5 py-3 text-right whitespace-nowrap">
                                        {item.price}
                                    </td>
                                    <td className="px-2.5 py-3 text-right whitespace-nowrap">
                                        {item.amount}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                <div className="mt-5 ml-auto w-full max-w-md">
                    <table className="w-full">
                        <tbody>
                            {layout.totals.map((row) => (
                                <tr
                                    key={row.label}
                                    className={
                                        row.emphasis
                                            ? 'border-t border-zinc-300 font-bold'
                                            : ''
                                    }
                                >
                                    <td className="py-1 pr-4 text-right">
                                        {row.label}
                                    </td>
                                    <td className="py-1 text-right whitespace-nowrap">
                                        {row.amount}
                                    </td>
                                </tr>
                            ))}
                            {layout.payments.map((payment) => (
                                <tr key={payment.label}>
                                    <td className="pt-2.5 pr-4 text-right">
                                        {payment.label}
                                    </td>
                                    <td className="pt-2.5 text-right whitespace-nowrap">
                                        {payment.amount}
                                    </td>
                                </tr>
                            ))}
                            <tr className="border-t border-zinc-900 font-bold">
                                <td className="pt-2 pr-4 text-right">
                                    Amount Due (INR):
                                </td>
                                <td className="pt-2 text-right whitespace-nowrap">
                                    {layout.amount_due}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <InvoiceFooter page={1} footerLabel={layout.footer_label} />
            </article>

            <article className="mx-auto mt-6 flex min-h-[980px] w-full max-w-[210mm] flex-col bg-white px-8 py-10 text-[13px] text-zinc-800 shadow-sm ring-1 ring-zinc-200">
                <InvoiceHeader layout={layout} logoDataUri={logoDataUri} />
                <hr className="my-4 border-zinc-300" />
                {layout.credit_note_reason ? (
                    <p className="mb-3">
                        <strong>Credit Note Reason:</strong>{' '}
                        {layout.credit_note_reason}
                    </p>
                ) : null}
                {layout.notes_terms ? (
                    <div>
                        <h3 className="mb-1.5 text-sm font-semibold">
                            Notes / Terms
                        </h3>
                        <p className="whitespace-pre-wrap">
                            {layout.notes_terms}
                        </p>
                    </div>
                ) : null}
                {layout.bank ? (
                    <div className="mt-3.5">
                        <p>Bank Details :</p>
                        <p>{layout.bank.legal_name_pan}</p>
                        {layout.bank.bank_name ? (
                            <p>{layout.bank.bank_name}</p>
                        ) : null}
                        <p>{layout.bank.account_line}</p>
                    </div>
                ) : null}
                <InvoiceFooter page={2} footerLabel={layout.footer_label} />
            </article>
        </div>
    );
}
