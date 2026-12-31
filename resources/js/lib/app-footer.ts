export function gmailComposeUrl(email: string, subject: string): string {
    const params = new URLSearchParams({
        view: 'cm',
        fs: '1',
        to: email,
        su: subject,
    });

    return `https://mail.google.com/mail/?${params.toString()}`;
}

export function phoneCopyValue(phones: Array<{ display: string }>): string {
    return phones.map((phone) => phone.display).join(', ');
}
