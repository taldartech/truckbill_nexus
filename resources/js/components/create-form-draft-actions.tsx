import { useState } from 'react';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import { Button } from '@/components/ui/button';

type Props = {
    enabled: boolean;
    onClear: () => void;
    disabled?: boolean;
};

export function CreateFormDraftClearButton({
    enabled,
    onClear,
    disabled = false,
}: Props) {
    const [open, setOpen] = useState(false);

    if (!enabled) {
        return null;
    }

    return (
        <>
            <Button
                type="button"
                variant="outline"
                disabled={disabled}
                data-testid="create-form-draft-clear"
                onClick={() => setOpen(true)}
            >
                Clear
            </Button>
            <ConfirmationDialog
                open={open}
                onOpenChange={setOpen}
                tone="delete"
                size="compact"
                title="Clear this form?"
                description="This removes the saved draft and resets every field on this Create form."
                confirmLabel="Clear form"
                dismissLabel="Keep editing"
                onConfirm={() => {
                    setOpen(false);
                    onClear();
                }}
            />
        </>
    );
}
