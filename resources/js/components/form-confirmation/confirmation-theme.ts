import {
    Ban,
    FilePlus2,
    PackageCheck,
    PencilLine,
    ReceiptText,
    RefreshCw,
    Scale,
    Trash2,
    Wallet,
    type LucideIcon,
} from 'lucide-react';

/**
 * Confirmation width by content (Rules §49). Standard confirmations must fit 1280×800 without
 * scrolling; `fullscreen` is for very large record sets reviewed with in-dialog pagination.
 */
export type ConfirmationSize =
    | 'compact'
    | 'medium'
    | 'large'
    | 'xl'
    | 'fullscreen';

/** Operation identity: colour, icon and default action labels (Rules §49). */
export type ConfirmationTone =
    | 'create'
    | 'update'
    | 'payment'
    | 'delivery'
    | 'invoice'
    | 'delete'
    | 'cancel'
    | 'status'
    | 'adjustment';

export type ConfirmationToneTheme = {
    icon: LucideIcon;
    /** Accent strip on the dialog's top edge. */
    accentClass: string;
    /** Header icon chip. */
    iconClass: string;
    /** Primary confirm button colours (white text on a WCAG AA background). */
    confirmClass: string;
    confirmLabel: string;
    dismissLabel: string;
    /** Destructive operations focus the dismiss action first. */
    focusDismiss: boolean;
};

export const CONFIRMATION_SIZE_CLASS: Record<ConfirmationSize, string> = {
    compact: 'sm:max-w-md',
    medium: 'sm:max-w-2xl',
    large: 'sm:max-w-4xl',
    xl: 'sm:max-w-6xl',
    fullscreen:
        'sm:max-h-[calc(100svh-8px)] sm:max-w-[min(96rem,calc(100vw-2rem))]',
};

const BLUE = {
    accentClass: 'border-t-blue-600',
    iconClass:
        'bg-blue-50 text-blue-700 ring-blue-200 dark:bg-blue-950 dark:text-blue-300 dark:ring-blue-900',
    confirmClass: 'bg-blue-600 text-white hover:bg-blue-700',
};
const AMBER = {
    accentClass: 'border-t-amber-500',
    iconClass:
        'bg-amber-50 text-amber-700 ring-amber-200 dark:bg-amber-950 dark:text-amber-300 dark:ring-amber-900',
    confirmClass: 'bg-amber-700 text-white hover:bg-amber-800',
};
const GREEN = {
    accentClass: 'border-t-emerald-600',
    iconClass:
        'bg-emerald-50 text-emerald-700 ring-emerald-200 dark:bg-emerald-950 dark:text-emerald-300 dark:ring-emerald-900',
    confirmClass: 'bg-emerald-700 text-white hover:bg-emerald-800',
};
const RED = {
    accentClass: 'border-t-red-600',
    iconClass:
        'bg-red-50 text-red-700 ring-red-200 dark:bg-red-950 dark:text-red-300 dark:ring-red-900',
    confirmClass: 'bg-red-700 text-white hover:bg-red-800',
};
const INDIGO = {
    accentClass: 'border-t-indigo-600',
    iconClass:
        'bg-indigo-50 text-indigo-700 ring-indigo-200 dark:bg-indigo-950 dark:text-indigo-300 dark:ring-indigo-900',
    confirmClass: 'bg-indigo-700 text-white hover:bg-indigo-800',
};

const BACK_TO_EDIT = 'Back to Edit';

export const CONFIRMATION_TONE: Record<
    ConfirmationTone,
    ConfirmationToneTheme
> = {
    create: {
        ...BLUE,
        icon: FilePlus2,
        confirmLabel: 'Confirm & Create',
        dismissLabel: BACK_TO_EDIT,
        focusDismiss: false,
    },
    update: {
        ...AMBER,
        icon: PencilLine,
        confirmLabel: 'Confirm & Update',
        dismissLabel: BACK_TO_EDIT,
        focusDismiss: false,
    },
    payment: {
        ...GREEN,
        icon: Wallet,
        confirmLabel: 'Confirm Payment',
        dismissLabel: BACK_TO_EDIT,
        focusDismiss: false,
    },
    delivery: {
        ...GREEN,
        icon: PackageCheck,
        confirmLabel: 'Confirm Delivery',
        dismissLabel: BACK_TO_EDIT,
        focusDismiss: false,
    },
    invoice: {
        ...BLUE,
        icon: ReceiptText,
        confirmLabel: 'Confirm Invoice',
        dismissLabel: BACK_TO_EDIT,
        focusDismiss: false,
    },
    delete: {
        ...RED,
        icon: Trash2,
        confirmLabel: 'Confirm Delete',
        dismissLabel: 'Go Back',
        focusDismiss: true,
    },
    cancel: {
        ...RED,
        icon: Ban,
        confirmLabel: 'Confirm Cancellation',
        dismissLabel: 'Go Back',
        focusDismiss: true,
    },
    status: {
        ...INDIGO,
        icon: RefreshCw,
        confirmLabel: 'Confirm Status Change',
        dismissLabel: 'Go Back',
        focusDismiss: false,
    },
    adjustment: {
        ...AMBER,
        icon: Scale,
        confirmLabel: 'Confirm Adjustment',
        dismissLabel: BACK_TO_EDIT,
        focusDismiss: false,
    },
};

/** Subtle semantic backgrounds for review sections. */
export type ConfirmationSectionTone =
    | 'neutral'
    | 'business'
    | 'route'
    | 'financial'
    | 'success'
    | 'warning'
    | 'destructive';

export const CONFIRMATION_SECTION_TONE_CLASS: Record<
    ConfirmationSectionTone,
    string
> = {
    neutral: 'border-border bg-card',
    business: 'border-[#2D8CFF]/20 bg-[#2D8CFF]/5',
    route: 'border-teal-500/20 bg-teal-500/5',
    financial:
        'border-slate-200 bg-slate-50/80 dark:border-border dark:bg-muted/30',
    success: 'border-emerald-500/25 bg-emerald-500/10',
    warning: 'border-amber-500/30 bg-amber-500/5',
    destructive: 'border-destructive/25 bg-destructive/5',
};
