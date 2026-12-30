import { router } from '@inertiajs/react';
import { useState } from 'react';
import { FbDetailCard } from '@/components/fb-detail';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

export type WhatsAppConsent = {
    granted: boolean;
    opted_out: boolean;
    url: string;
};

type Props = {
    consent: WhatsAppConsent;
    partyName: string;
};

function statusText({ granted, opted_out: optedOut }: WhatsAppConsent): string {
    if (optedOut) {
        return 'Replied STOP on WhatsApp. No messages can be sent until they reply START.';
    }

    return granted
        ? 'Agreed to receive WhatsApp messages from your company.'
        : 'No WhatsApp consent recorded, so messages cannot be sent.';
}

export function PartyWhatsAppConsent({ consent, partyName }: Props) {
    const [confirming, setConfirming] = useState(false);
    const [processing, setProcessing] = useState(false);

    const submit = () => {
        router.visit(consent.url, {
            method: consent.granted ? 'delete' : 'post',
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onSuccess: () => setConfirming(false),
            onFinish: () => setProcessing(false),
        });
    };

    return (
        <FbDetailCard
            title="WhatsApp Consent"
            actions={
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onClick={() => setConfirming(true)}
                >
                    {consent.granted ? 'Withdraw consent' : 'Record consent'}
                </Button>
            }
        >
            <p className="px-4 py-3 text-sm">{statusText(consent)}</p>
            <Dialog open={confirming} onOpenChange={setConfirming}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {consent.granted
                                ? 'Withdraw WhatsApp consent?'
                                : 'Record WhatsApp consent?'}
                        </DialogTitle>
                        <DialogDescription>
                            {consent.granted
                                ? `${partyName} will not receive any more WhatsApp messages from your company, including messages waiting to be sent.`
                                : `Record this only if ${partyName} has agreed to receive WhatsApp messages from your company.`}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={processing}
                            onClick={() => setConfirming(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="button"
                            variant={
                                consent.granted ? 'destructive' : 'default'
                            }
                            disabled={processing}
                            onClick={submit}
                        >
                            {consent.granted ? 'Withdraw' : 'Record consent'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </FbDetailCard>
    );
}
