export function InvoicePrintTerms({ terms }: { terms?: string | null }) {
    const text = terms?.trim() ?? '';
    if (text === '') {
        return null;
    }

    return (
        <section className="mt-2 text-[7.4pt] leading-snug whitespace-pre-wrap">
            <p className="font-semibold">Terms & Conditions</p>
            <p>{text}</p>
        </section>
    );
}
