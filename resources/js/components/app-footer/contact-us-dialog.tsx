import {
    Building2,
    Clock3,
    ExternalLink,
    Headset,
    Mail,
    Phone,
} from 'lucide-react';
import { CopyValueButton } from '@/components/app-footer/copy-value-button';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { gmailComposeUrl, phoneCopyValue } from '@/lib/app-footer';
import type { AppFooterShare } from '@/types';

type ContactUsDialogProps = {
    footer: AppFooterShare;
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

export function ContactUsDialog({
    footer,
    open,
    onOpenChange,
}: ContactUsDialogProps) {
    const contact = footer.contact;
    const composeUrl = gmailComposeUrl(contact.email, contact.email_subject);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                className="gap-0 overflow-hidden p-0 sm:max-w-[530px] [&>button]:hidden"
                data-testid="contact-us-dialog"
            >
                <DialogHeader className="gap-0 bg-[var(--brand-green)] px-4 py-4 text-left text-white sm:px-5">
                    <div className="flex items-start gap-3">
                        <div className="flex size-11 shrink-0 items-center justify-center rounded-full bg-white text-[var(--brand-green)] shadow-sm">
                            <Headset className="size-5" aria-hidden />
                        </div>
                        <div className="min-w-0">
                            <DialogTitle className="text-base font-bold text-white">
                                Contact Us
                            </DialogTitle>
                            <DialogDescription className="mt-1 text-sm font-medium text-white/95">
                                {contact.subtitle}
                            </DialogDescription>
                        </div>
                    </div>
                </DialogHeader>

                <div className="space-y-3 px-4 py-4 sm:px-5">
                    <p className="text-sm leading-relaxed text-muted-foreground">
                        {contact.intro}
                    </p>

                    <div className="flex flex-col gap-3 rounded-lg border border-emerald-200 bg-emerald-50 p-3 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex min-w-0 items-center gap-3">
                            <a
                                href={composeUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="flex size-10 shrink-0 items-center justify-center rounded-full bg-emerald-700 text-white shadow-sm"
                                title={`Compose email to ${contact.email}`}
                            >
                                <Mail className="size-4" aria-hidden />
                                <span className="sr-only">
                                    Email {contact.email}
                                </span>
                            </a>
                            <div className="min-w-0">
                                <div className="text-[0.7rem] font-bold tracking-wide text-slate-600 uppercase">
                                    Email Support
                                </div>
                                <a
                                    href={composeUrl}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="block truncate text-sm font-bold text-emerald-800 hover:underline"
                                >
                                    {contact.email}
                                </a>
                            </div>
                        </div>
                        <CopyValueButton
                            value={contact.email}
                            label="Copy email address"
                            className="border-emerald-600 text-emerald-800"
                        />
                    </div>

                    <div className="flex flex-col gap-3 rounded-lg border border-blue-200 bg-blue-50 p-3 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex min-w-0 items-center gap-3">
                            <a
                                href={
                                    contact.phones[0]
                                        ? `tel:${contact.phones[0].tel}`
                                        : undefined
                                }
                                className="flex size-10 shrink-0 items-center justify-center rounded-full bg-blue-600 text-white shadow-sm"
                                title="Call helpline"
                            >
                                <Phone className="size-4" aria-hidden />
                                <span className="sr-only">Call helpline</span>
                            </a>
                            <div className="min-w-0">
                                <div className="text-[0.7rem] font-bold tracking-wide text-slate-600 uppercase">
                                    Helpline & Contact
                                </div>
                                <div className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm font-bold text-blue-700">
                                    {contact.phones.map((phone, index) => (
                                        <span
                                            key={phone.tel}
                                            className="inline-flex items-center gap-2"
                                        >
                                            {index > 0 ? (
                                                <span
                                                    className="text-slate-400"
                                                    aria-hidden
                                                >
                                                    •
                                                </span>
                                            ) : null}
                                            <a
                                                href={`tel:${phone.tel}`}
                                                className="hover:underline"
                                                title={`Call ${phone.display}`}
                                            >
                                                {phone.display}
                                            </a>
                                        </span>
                                    ))}
                                </div>
                            </div>
                        </div>
                        <CopyValueButton
                            value={phoneCopyValue(contact.phones)}
                            label="Copy helpline numbers"
                            className="border-blue-600 text-blue-700"
                        />
                    </div>

                    <div className="space-y-2 rounded-lg border border-border bg-muted/40 p-3 text-sm">
                        <div className="flex flex-col gap-1 border-b border-border pb-2 sm:flex-row sm:items-center sm:justify-between">
                            <span className="inline-flex items-center gap-2 text-muted-foreground">
                                <Clock3
                                    className="size-4 text-amber-500"
                                    aria-hidden
                                />
                                Working Hours:
                            </span>
                            <span className="font-semibold text-foreground">
                                {contact.working_hours}
                            </span>
                        </div>
                        <div className="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                            <span className="inline-flex items-center gap-2 text-muted-foreground">
                                <Building2 className="size-4" aria-hidden />
                                Product by:
                            </span>
                            <a
                                href={footer.company_url}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="inline-flex items-center gap-1 font-semibold text-[var(--brand-green)] hover:underline"
                            >
                                {footer.company_name}
                                <ExternalLink
                                    className="size-3.5"
                                    aria-hidden
                                />
                            </a>
                        </div>
                    </div>
                </div>

                <DialogFooter className="border-t border-border bg-muted/30 px-4 py-3 sm:px-5">
                    <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        onClick={() => onOpenChange(false)}
                    >
                        Close
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
