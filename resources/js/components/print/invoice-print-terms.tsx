export function InvoicePrintTerms({
    terms,
    phone,
    email,
}: {
    terms?: string | null;
    phone?: string | null;
    email?: string | null;
}) {
    const text = terms?.trim() ?? '';
    const phoneText = phone?.trim() ?? '';
    const emailText = email?.trim() ?? '';
    if (text === '' && phoneText === '' && emailText === '') {
        return null;
    }

    return (
        <section className="mt-2 text-[7.4pt] leading-snug whitespace-pre-wrap">
            {text !== '' ? (
                <>
                    <p className="font-semibold">Terms & Conditions</p>
                    <p>{text}</p>
                </>
            ) : null}
            {phoneText !== '' ? <p>Phone: {phoneText}</p> : null}
            {emailText !== '' ? <p>Email: {emailText}</p> : null}
        </section>
    );
}
