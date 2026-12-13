export function printPdfFromUrl(url: string): void {
    const iframe = document.createElement('iframe');
    iframe.style.position = 'fixed';
    iframe.style.right = '0';
    iframe.style.bottom = '0';
    iframe.style.width = '0';
    iframe.style.height = '0';
    iframe.style.border = '0';
    iframe.src = url;

    const cleanup = () => {
        window.setTimeout(() => {
            iframe.remove();
        }, 60_000);
    };

    iframe.onload = () => {
        try {
            iframe.contentWindow?.focus();
            iframe.contentWindow?.print();
        } catch {
            window.open(url, '_blank', 'noopener,noreferrer');
        }
        cleanup();
    };

    iframe.onerror = () => {
        iframe.remove();
        window.open(url, '_blank', 'noopener,noreferrer');
    };

    document.body.appendChild(iframe);
}
