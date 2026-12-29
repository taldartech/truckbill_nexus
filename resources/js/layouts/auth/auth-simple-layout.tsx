import { Link } from '@inertiajs/react';
import { AppFooter } from '@/components/app-footer/app-footer';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

export default function AuthSimpleLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    return (
        <div className="flex min-h-svh flex-col bg-[var(--brand-surface)] pb-0">
            <div className="flex flex-1 flex-col items-center justify-center gap-4 p-4 md:p-8">
                <div className="w-full max-w-sm rounded-lg border border-border bg-white p-5 shadow-none md:p-6">
                    <div className="flex flex-col gap-6">
                        <div className="flex flex-col items-center gap-3">
                            <Link
                                href={home()}
                                className="flex flex-col items-center gap-2 font-medium"
                            >
                                <div className="mb-1 flex h-14 w-14 items-center justify-center rounded-xl bg-white ring-1 ring-border/60">
                                    <img
                                        src="/brand/truckbill-logo.svg"
                                        alt="TruckBill"
                                        className="size-12 object-contain"
                                    />
                                </div>
                                <span className="text-lg font-semibold tracking-tight text-[var(--brand-ink)]">
                                    TruckBill
                                </span>
                                <span className="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                    Transport. Billing. Simplified.
                                </span>
                                <span className="sr-only">{title}</span>
                            </Link>

                            <div className="space-y-2 text-center">
                                <h1 className="text-xl font-semibold tracking-tight">
                                    {title}
                                </h1>
                                {description ? (
                                    <p className="text-center text-sm text-muted-foreground">
                                        {description}
                                    </p>
                                ) : null}
                            </div>
                        </div>
                        {children}
                    </div>
                </div>
            </div>
            <AppFooter showHelp={false} />
        </div>
    );
}
