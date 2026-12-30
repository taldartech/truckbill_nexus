import { CircleAlert } from 'lucide-react';
import {
    createContext,
    useContext,
    useRef,
    useState,
    type ReactNode,
} from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';
import {
    CONFIRMATION_SIZE_CLASS,
    CONFIRMATION_TONE,
    type ConfirmationSize,
    type ConfirmationTone,
} from './confirmation-theme';
import type { FormConfirmationReason } from './types';

/** A second click inside this window is ignored even before `processing` turns on. */
const DUPLICATE_SUBMIT_WINDOW_MS = 1000;
const AUTOFOCUS_ATTRIBUTE = 'data-confirmation-autofocus';

export type ConfirmationSecondaryAction = {
    label: string;
    onClick: () => void;
};

export type ConfirmationDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    tone: ConfirmationTone;
    size?: ConfirmationSize;
    title: string;
    description?: ReactNode;
    /** Operation-specific review layout. */
    children?: ReactNode;
    /** Defaults to the tone's label (e.g. "Confirm & Create"). */
    confirmLabel?: string;
    /** Defaults to the tone's label ("Back to Edit" / "Go Back"). */
    dismissLabel?: string;
    /** Receives the trimmed mandatory remark when `reason` is set. */
    onConfirm: (remark?: string) => void;
    /** Explicit dismiss through the dismiss button (e.g. reset an unconfirmed Payee). */
    onDismiss?: () => void;
    secondaryAction?: ConfirmationSecondaryAction;
    processing?: boolean;
    /** Submission failure; stays visible until the dialog closes or the caller clears it. */
    error?: ReactNode;
    /** Capture a mandatory remark inside the dialog. */
    reason?: FormConfirmationReason;
    /** Render the remark where the layout places `ConfirmationReasonField` instead of after it. */
    inlineReason?: boolean;
    confirmDisabled?: boolean;
};

const ReasonFieldContext = createContext<ReactNode>(null);

/** Slot for the mandatory remark inside a multi-column review (`inlineReason`). */
export function ConfirmationReasonField() {
    return <>{useContext(ReasonFieldContext)}</>;
}

/**
 * Shared confirmation shell (Rules §49): sizing, operation tone, compact header and footer,
 * focus management, loading and duplicate-submit guard, persistent error slot and an optional
 * mandatory remark. Each operation renders its own review layout as `children`.
 */
export function ConfirmationDialog({
    open,
    onOpenChange,
    tone,
    size = 'medium',
    title,
    description,
    processing = false,
    ...bodyProps
}: ConfirmationDialogProps) {
    const theme = CONFIRMATION_TONE[tone];
    const Icon = theme.icon;

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                if (!next && processing) {
                    return;
                }
                onOpenChange(next);
            }}
        >
            <DialogContent
                data-testid="confirmation-dialog"
                data-confirmation-tone={tone}
                data-confirmation-size={size}
                aria-busy={processing || undefined}
                className={cn(
                    'flex max-h-[calc(100svh-0.5rem)] w-[calc(100vw-1rem)] flex-col gap-0 overflow-hidden border-t-4 p-0 sm:max-h-[calc(100svh-1rem)] sm:w-full',
                    theme.accentClass,
                    CONFIRMATION_SIZE_CLASS[size],
                )}
                style={{ maxHeight: 'calc(100svh - 8px)' }}
                onOpenAutoFocus={(event) => {
                    const target = event.currentTarget;
                    if (!(target instanceof HTMLElement)) {
                        return;
                    }
                    const preferred = target.querySelector<HTMLElement>(
                        `[${AUTOFOCUS_ATTRIBUTE}]`,
                    );
                    if (preferred) {
                        event.preventDefault();
                        preferred.focus();
                    }
                }}
            >
                <DialogHeader
                    className={cn(
                        'shrink-0 flex-row items-start gap-3 border-b border-border pr-12 text-left',
                        size === 'fullscreen' ? 'px-4 py-1.5' : 'px-5 py-3',
                    )}
                >
                    <span
                        className={cn(
                            'inline-flex shrink-0 items-center justify-center rounded-lg ring-1',
                            size === 'fullscreen' ? 'size-8' : 'size-9',
                            theme.iconClass,
                        )}
                        aria-hidden
                    >
                        <Icon
                            className={
                                size === 'fullscreen' ? 'size-4' : 'size-5'
                            }
                        />
                    </span>
                    <div className="min-w-0 space-y-0.5">
                        <DialogTitle className="text-base leading-snug">
                            {title}
                        </DialogTitle>
                        {description ? (
                            <DialogDescription>{description}</DialogDescription>
                        ) : null}
                    </div>
                </DialogHeader>
                <ConfirmationDialogBody
                    tone={tone}
                    size={size}
                    processing={processing}
                    onClose={() => onOpenChange(false)}
                    {...bodyProps}
                />
            </DialogContent>
        </Dialog>
    );
}

type BodyProps = Omit<
    ConfirmationDialogProps,
    'open' | 'onOpenChange' | 'title' | 'description'
> & { processing: boolean; onClose: () => void };

/** Mounted only while open, so the remark and submit guard reset on every opening. */
function ConfirmationDialogBody({
    tone,
    size = 'medium',
    children,
    confirmLabel,
    dismissLabel,
    onConfirm,
    onDismiss,
    secondaryAction,
    processing,
    error,
    reason,
    inlineReason = false,
    confirmDisabled = false,
    onClose,
}: BodyProps) {
    const theme = CONFIRMATION_TONE[tone];
    const [remark, setRemark] = useState('');
    const [remarkError, setRemarkError] = useState<string | null>(null);
    const lastSubmitAt = useRef(0);

    const guardSubmit = (submit: () => void) => {
        const now = Date.now();
        if (
            processing ||
            now - lastSubmitAt.current < DUPLICATE_SUBMIT_WINDOW_MS
        ) {
            return;
        }
        lastSubmitAt.current = now;
        submit();
    };

    const confirm = () => {
        if (!reason) {
            guardSubmit(() => onConfirm());
            return;
        }
        const trimmed = remark.trim();
        if (trimmed === '') {
            setRemarkError(`${reason.label ?? 'Reason'} is required.`);
            return;
        }
        setRemarkError(null);
        guardSubmit(() => onConfirm(trimmed));
    };

    const autofocus = { [AUTOFOCUS_ATTRIBUTE]: '' };

    const dense = size === 'fullscreen' || size === 'xl';
    const reasonField = reason ? (
        <div className={cn('space-y-1', dense && 'space-y-1')}>
            <Label htmlFor="confirmation-reason" required>
                {reason.label ?? 'Reason'}
            </Label>
            <textarea
                id="confirmation-reason"
                className={cn(
                    'w-full rounded-md border border-input bg-background px-3 py-2 text-sm',
                    dense ? 'min-h-12' : 'min-h-16',
                )}
                value={remark}
                maxLength={1000}
                placeholder={reason.placeholder}
                disabled={processing}
                aria-invalid={Boolean(remarkError ?? reason.error) || undefined}
                onChange={(event) => {
                    setRemark(event.target.value);
                    setRemarkError(null);
                }}
                {...autofocus}
            />
            <InputError message={remarkError ?? reason.error ?? undefined} />
        </div>
    ) : null;

    return (
        <>
            <div
                className={cn(
                    'min-h-0 flex-1 overflow-y-auto',
                    dense ? 'space-y-1.5 px-4 py-1.5' : 'space-y-4 px-5 py-4',
                )}
                data-confirmation-body
            >
                {error ? (
                    <div
                        className="flex gap-2.5 rounded-md border border-destructive/40 bg-destructive/5 p-3 text-sm text-foreground"
                        role="alert"
                        data-testid="confirmation-error"
                    >
                        <CircleAlert
                            className="mt-0.5 size-4 shrink-0 text-destructive"
                            aria-hidden
                        />
                        <div className="min-w-0 space-y-1">{error}</div>
                    </div>
                ) : null}

                <ReasonFieldContext.Provider
                    value={inlineReason ? reasonField : null}
                >
                    {children}
                </ReasonFieldContext.Provider>

                {inlineReason ? null : reasonField}
            </div>

            <DialogFooter
                className={cn(
                    'shrink-0 flex-col-reverse gap-2 border-t border-border bg-muted/30 sm:flex-row sm:justify-end',
                    dense ? 'px-4 py-2' : 'px-5 py-3',
                )}
            >
                <Button
                    type="button"
                    variant="outline"
                    disabled={processing}
                    onClick={() => {
                        onDismiss?.();
                        onClose();
                    }}
                    {...(!reason && theme.focusDismiss ? autofocus : {})}
                >
                    {dismissLabel ?? theme.dismissLabel}
                </Button>
                {secondaryAction ? (
                    <Button
                        type="button"
                        variant="secondary"
                        disabled={processing || confirmDisabled}
                        onClick={() => guardSubmit(secondaryAction.onClick)}
                    >
                        {secondaryAction.label}
                    </Button>
                ) : null}
                <Button
                    type="button"
                    className={theme.confirmClass}
                    disabled={processing || confirmDisabled}
                    onClick={confirm}
                    data-testid="confirmation-confirm"
                    {...(!reason && !theme.focusDismiss ? autofocus : {})}
                >
                    {processing ? <Spinner aria-hidden /> : null}
                    {processing
                        ? 'Processing…'
                        : (confirmLabel ?? theme.confirmLabel)}
                </Button>
            </DialogFooter>
        </>
    );
}
