export type SubscriptionInvoiceLayout = {
    heading: string;
    document_kind: string;
    invoice_number: string;
    invoice_date: string;
    sac_code: string;
    stored_sac_code: string;
    sac_review: string | null;
    footer_label: string;
    validity: string | null;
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
        includes: string[];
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

export function SubscriptionInvoiceDocument({ layout, logoDataUri }: Props) {
    return (
        <div
            className="overflow-x-auto"
            data-testid="subscription-invoice-document"
        >
            <article className="mx-auto w-full max-w-[210mm] bg-white px-8 py-7 text-[12px] leading-5 text-zinc-800 shadow-sm ring-1 ring-zinc-200">
                <div className="flex items-start justify-between gap-4">
                    <div>
                        {logoDataUri ? (
                            <img
                                src={logoDataUri}
                                alt="Supplier Logo"
                                className="max-h-[52px] max-w-[150px] object-contain"
                            />
                        ) : null}
                    </div>
                    <div className="text-right">
                        <h2 className="mb-2 text-[28px] font-normal tracking-wide">
                            {layout.heading}
                        </h2>
                        {layout.supplier.legal_name ? (
                            <p className="font-bold">
                                {layout.supplier.legal_name}
                            </p>
                        ) : null}
                        {layout.supplier.gstin_line ? (
                            <p>{layout.supplier.gstin_line}</p>
                        ) : null}
                        {layout.supplier.address_lines.map((line, index) => (
                            <p key={`supplier-${index}`}>{line}</p>
                        ))}
                        {layout.supplier.phone ? (
                            <p className="mt-1.5">{layout.supplier.phone}</p>
                        ) : null}
                        {layout.supplier.website ? (
                            <p>{layout.supplier.website}</p>
                        ) : null}
                    </div>
                </div>

                <hr className="my-3 border-zinc-300" />

                <div className="flex flex-col gap-4 sm:flex-row sm:justify-between">
                    <div className="sm:w-[54%]">
                        <p className="text-[10px] tracking-[0.08em] text-zinc-400">
                            BILL TO
                        </p>
                        <p className="mt-0.5 font-bold">
                            {layout.customer.name_line}
                        </p>
                        {layout.customer.contact_person ? (
                            <p>{layout.customer.contact_person}</p>
                        ) : null}
                        {layout.customer.address_lines.map((line, index) => (
                            <p key={`customer-${index}`}>{line}</p>
                        ))}
                        {layout.customer.phone ? (
                            <p className="mt-1.5">{layout.customer.phone}</p>
                        ) : null}
                        {layout.customer.email ? (
                            <p>{layout.customer.email}</p>
                        ) : null}
                    </div>
                    <div className="sm:w-[42%]">
                        <table className="w-full text-sm">
                            <tbody>
                                <tr>
                                    <td className="py-0.5 pr-3 text-right font-bold whitespace-nowrap">
                                        Invoice Number:
                                    </td>
                                    <td className="py-0.5 text-right whitespace-nowrap">
                                        {layout.invoice_number}
                                    </td>
                                </tr>
                                <tr>
                                    <td className="py-0.5 pr-3 text-right font-bold whitespace-nowrap">
                                        Invoice Date:
                                    </td>
                                    <td className="py-0.5 text-right">
                                        {layout.invoice_date}
                                    </td>
                                </tr>
                                <tr>
                                    <td className="py-0.5 pr-3 text-right font-bold whitespace-nowrap">
                                        SAC Code:
                                    </td>
                                    <td className="py-0.5 text-right">
                                        {layout.sac_code}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                {layout.credit_note_reason ? (
                    <p className="mt-2">
                        <strong>Credit Note Reason:</strong>{' '}
                        {layout.credit_note_reason}
                    </p>
                ) : null}

                <div className="mt-3 overflow-x-auto">
                    <table className="w-full border-collapse text-left">
                        <thead>
                            <tr className="bg-zinc-700 text-white">
                                <th className="px-2 py-1.5 font-bold">Items</th>
                                <th className="px-2 py-1.5 text-right font-bold">
                                    Quantity
                                </th>
                                <th className="px-2 py-1.5 text-right font-bold">
                                    Price
                                </th>
                                <th className="px-2 py-1.5 text-right font-bold">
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
                                    <td className="px-2 py-2">
                                        <p className="font-bold">
                                            {item.title}
                                        </p>
                                        {item.subtitle ? (
                                            <p>{item.subtitle}</p>
                                        ) : null}
                                        {item.includes.length > 0 ? (
                                            <p className="mt-1">
                                                Includes:{' '}
                                                {item.includes.join(', ')}
                                            </p>
                                        ) : null}
                                    </td>
                                    <td className="px-2 py-2 text-right whitespace-nowrap">
                                        {item.quantity}
                                    </td>
                                    <td className="px-2 py-2 text-right whitespace-nowrap">
                                        {item.price}
                                    </td>
                                    <td className="px-2 py-2 text-right whitespace-nowrap">
                                        {item.amount}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                {layout.validity ? (
                    <p className="mt-2">{layout.validity}</p>
                ) : null}

                <div className="mt-3 ml-auto w-full max-w-md">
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
                                    <td className="py-0.5 pr-4 text-right">
                                        {row.label}
                                    </td>
                                    <td className="py-0.5 text-right whitespace-nowrap">
                                        {row.amount}
                                    </td>
                                </tr>
                            ))}
                            {layout.payments.map((payment) => (
                                <tr key={payment.label}>
                                    <td className="pt-1.5 pr-4 text-right">
                                        {payment.label}
                                    </td>
                                    <td className="pt-1.5 text-right whitespace-nowrap">
                                        {payment.amount}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                {layout.notes_terms || layout.bank ? (
                    <div className="mt-4">
                        {layout.notes_terms ? (
                            <div>
                                <h3 className="mb-1 text-sm font-semibold">
                                    Notes / Terms
                                </h3>
                                <p className="whitespace-pre-wrap">
                                    {layout.notes_terms}
                                </p>
                            </div>
                        ) : null}
                        {layout.bank ? (
                            <div className="mt-2">
                                <p>Bank Details :</p>
                                <p>{layout.bank.legal_name_pan}</p>
                                {layout.bank.bank_name ? (
                                    <p>{layout.bank.bank_name}</p>
                                ) : null}
                                <p>{layout.bank.account_line}</p>
                            </div>
                        ) : null}
                    </div>
                ) : null}

                <p className="mt-4 text-center text-xs text-zinc-400">
                    {layout.footer_label}
                </p>
            </article>
        </div>
    );
}
