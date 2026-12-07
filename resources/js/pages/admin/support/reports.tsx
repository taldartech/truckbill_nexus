import { Head } from '@inertiajs/react';
import { PageShell } from '@/components/page-shell';

type Props = {
    summary: {
        total: number;
        open: number;
        in_progress: number;
        waiting_for_customer: number;
        resolved: number;
        closed: number;
        reopened: number;
    };
};

export default function AdminSupportReports({ summary }: Props) {
    const rows = Object.entries(summary);

    return (
        <>
            <Head title="Support Reports" />
            <PageShell
                title="Support Reports"
                description="Snapshot counts for the platform support module."
            >
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {rows.map(([key, value]) => (
                        <motion
                            key={key}
                            className="rounded-lg border p-4"
                        >
                            <div className="text-xs uppercase text-muted-foreground">
                                {key.replaceAll('_', ' ')}
                            </div>
                            <div className="text-2xl font-semibold">{value}</div>
                        </motion>
                    ))}
                </div>
            </PageShell>
        </>
    );
}

function motion({
    children,
    className,
}: {
    children: React.ReactNode;
    className?: string;
}) {
    return <div className={className}>{children}</div>;
}