import { Link, usePage } from '@inertiajs/react';
import { useLayoutEffect, useRef, useState } from 'react';
import { ContactUsDialog } from '@/components/app-footer/contact-us-dialog';
import { cn } from '@/lib/utils';

const footerLinkClassName =
    'shrink-0 font-medium whitespace-nowrap text-muted-foreground hover:text-foreground';

type FooterLayout = 'single' | 'double' | 'triple';

const SINGLE_ROW_GAP = 12;
const DOUBLE_ROW_GAP = 8;

export function AppFooter({
    className,
    showHelp = true,
}: {
    className?: string;
    showHelp?: boolean;
}) {
    const footer = usePage().props.appFooter;
    const [contactOpen, setContactOpen] = useState(false);
    const [layout, setLayout] = useState<FooterLayout>('triple');
    const containerRef = useRef<HTMLDivElement>(null);
    const brandingRef = useRef<HTMLDivElement>(null);
    const linksRef = useRef<HTMLDivElement>(null);
    const metaRef = useRef<HTMLDivElement>(null);

    useLayoutEffect(() => {
        const container = containerRef.current;
        const branding = brandingRef.current;
        const links = linksRef.current;
        const meta = metaRef.current;

        if (!container || !branding || !links || !meta) {
            return undefined;
        }

        const measure = (): void => {
            const available = container.clientWidth;
            const brandingWidth = branding.offsetWidth;
            const linksWidth = links.offsetWidth;
            const metaWidth = meta.offsetWidth;

            if (
                brandingWidth + linksWidth + metaWidth + SINGLE_ROW_GAP * 2 <=
                available
            ) {
                setLayout('single');
                return;
            }

            if (brandingWidth + metaWidth + DOUBLE_ROW_GAP <= available) {
                setLayout('double');
                return;
            }

            setLayout('triple');
        };

        measure();

        const observer = new ResizeObserver(measure);
        observer.observe(container);
        observer.observe(branding);
        observer.observe(links);
        observer.observe(meta);
        void document.fonts?.ready.then(measure);

        return () => observer.disconnect();
    }, [showHelp]);

    if (!footer) {
        return null;
    }

    return (
        <>
            <footer
                data-testid="app-footer"
                data-layout={layout}
                className={cn(
                    'sticky bottom-0 z-20 mt-auto shrink-0 border-t border-border bg-background px-2 py-1.5 text-muted-foreground sm:px-3 md:px-4 md:py-2 print:hidden',
                    className,
                )}
            >
                <div
                    ref={containerRef}
                    className={cn(
                        'flex items-center',
                        layout === 'single' &&
                            'flex-row flex-nowrap justify-between gap-x-3',
                        layout === 'double' &&
                            'flex-row flex-wrap justify-between gap-x-2 gap-y-1',
                        layout === 'triple' && 'flex-col justify-center gap-1',
                    )}
                >
                    <div
                        ref={brandingRef}
                        data-testid="app-footer-branding"
                        className={cn(
                            'inline-flex shrink-0 flex-nowrap items-center gap-x-1 text-xs whitespace-nowrap',
                            layout === 'single' && 'order-1',
                            layout === 'double' && 'order-2',
                            layout === 'triple' && 'order-2 justify-center',
                        )}
                    >
                        <span className="font-bold text-foreground">
                            {footer.product_name}
                        </span>
                        <span
                            className="font-semibold text-slate-500"
                            aria-hidden
                        >
                            —
                        </span>
                        <span className="inline-flex flex-nowrap items-center gap-x-1">
                            <span>A Product of</span>
                            <a
                                href={footer.company_url}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="font-semibold whitespace-nowrap text-[var(--brand-green)] hover:underline"
                            >
                                {footer.company_name}
                            </a>
                        </span>
                    </div>

                    <nav
                        aria-label="Footer Navigation"
                        data-testid="app-footer-links"
                        className={cn(
                            layout === 'single' && 'order-2',
                            layout !== 'single' &&
                                'order-1 flex w-full justify-center',
                        )}
                    >
                        <div
                            ref={linksRef}
                            className={cn(
                                'inline-flex shrink-0 flex-nowrap items-center gap-x-1 text-[0.6875rem] leading-none sm:gap-x-1.5 sm:text-xs',
                            )}
                        >
                            {showHelp && footer.help.tickets_url ? (
                                <>
                                    <Link
                                        href={footer.help.tickets_url}
                                        className={footerLinkClassName}
                                    >
                                        Help & Support
                                    </Link>
                                    <span
                                        className="text-slate-400"
                                        aria-hidden
                                    >
                                        •
                                    </span>
                                </>
                            ) : null}
                            <a
                                href={footer.privacy_url}
                                target="_blank"
                                rel="noopener noreferrer"
                                className={footerLinkClassName}
                            >
                                Privacy Policy
                            </a>
                            <span className="text-slate-400" aria-hidden>
                                •
                            </span>
                            <a
                                href={footer.terms_url}
                                target="_blank"
                                rel="noopener noreferrer"
                                className={footerLinkClassName}
                            >
                                Terms & Conditions
                            </a>
                            <span className="text-slate-400" aria-hidden>
                                •
                            </span>
                            <button
                                type="button"
                                className={footerLinkClassName}
                                onClick={() => setContactOpen(true)}
                            >
                                Contact Us
                            </button>
                        </div>
                    </nav>

                    <div
                        ref={metaRef}
                        data-testid="app-footer-meta"
                        className={cn(
                            'inline-flex shrink-0 flex-nowrap items-center gap-1.5 text-xs',
                            layout === 'triple'
                                ? 'order-3 justify-center'
                                : 'order-3',
                        )}
                    >
                        <span className="whitespace-nowrap">
                            © {footer.copyright_year} {footer.product_name}. All
                            rights reserved.
                        </span>
                        <span
                            className="inline-flex items-center rounded-full bg-[var(--brand-green)] px-1.5 py-0.5 text-[0.6rem] font-semibold text-white md:px-2 md:text-[0.65rem]"
                            title="Application Version"
                        >
                            {footer.version_label}
                        </span>
                    </div>
                </div>
            </footer>

            <ContactUsDialog
                footer={footer}
                open={contactOpen}
                onOpenChange={setContactOpen}
            />
        </>
    );
}
