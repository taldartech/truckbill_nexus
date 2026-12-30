import { Mail } from 'lucide-react';
import { DocumentCommunicationHistory } from '@/components/communications/document-communication-history';
import { DocumentShareDialog } from '@/components/communications/document-share-dialog';
import type { DocumentCommunicationSummary } from '@/components/communications/types';
import { WhatsAppSendButton } from '@/components/communications/whatsapp-send-button';

type Props = {
    communication?: DocumentCommunicationSummary | null;
};

export function DocumentCommunicationPanel({ communication }: Props) {
    if (!communication) {
        return null;
    }

    return (
        <section className="rounded-xl border border-border bg-card p-4 shadow-xs">
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                    <Mail
                        className="size-4 text-muted-foreground"
                        aria-hidden
                    />
                    <h2 className="text-sm font-semibold">
                        Communications &amp; Sharing History
                    </h2>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <WhatsAppSendButton
                        subjectType={communication.subject_type}
                        subjectId={communication.subject_id}
                    />
                    {communication.can_share ? (
                        <DocumentShareDialog summary={communication} />
                    ) : null}
                </div>
            </div>
            <DocumentCommunicationHistory history={communication.history} />
        </section>
    );
}
