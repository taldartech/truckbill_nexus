export function InvoicePrintTerms({ terms }: { terms?: string | null }) {
    const text = terms?.trim() ?? '';
    if (text === '') {
        return null;
    }

    return (
        <section className="mt-2 text-[7.4pt] leading-snug whitespace-pre-wrap">
            <p className="m-0 font-semibold">Terms & Conditions</p>
            <p className="mt-0.5">{text}</p>
        </section>
    );
}
