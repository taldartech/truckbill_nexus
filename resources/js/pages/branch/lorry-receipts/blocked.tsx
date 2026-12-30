import { Head, Link } from '@inertiajs/react';
import { PageShell } from '@/components/page-shell';
import ShellEmptyState from '@/components/shell-empty-state';
import { Button } from '@/components/ui/button';

type Props = {
    reason: string;
    urls: { index: string };
};

export default function LorryReceiptBlocked({ reason, urls }: Props) {
    return (
        <>
            <Head title="LR unavailable" />
            <PageShell
                title="Cannot create lorry receipt"
                backHref={urls.index}
                backLabel="Back to lorry receipts"
            >
                <ShellEmptyState
                    title="Workflow context unavailable"
                    description={reason}
                    action={
                        <Button variant="secondary" asChild>
                            <Link href={urls.index}>Return to list</Link>
                        </Button>
                    }
                />
            </PageShell>
        </>
    );
}
