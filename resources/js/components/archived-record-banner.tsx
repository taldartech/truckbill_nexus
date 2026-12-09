import { Link } from '@inertiajs/react';
import { Archive, ArrowLeft } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

export type ArchivedRecordInfo = {
    deleted_at?: string | null;
    deleted_by_name?: string | null;
    remark?: string | null;
};

type Props = {
    info?: ArchivedRecordInfo | null;
    backHref?: string | null;
    backLabel?: string;
    recordLabel?: string;
    className?: string;
};

export function ArchivedRecordBanner({
    info,
    backHref,
    backLabel = 'Back to Archived',
    recordLabel = 'record',
    className = '',
}: Props) {
    return (
        <div
            role="status"
            data-testid="archived-record-banner"
            className={`flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-950 ${className}`}
        >
            <div className="space-y-1">
                <div className="flex flex-wrap items-center gap-2">
                    <Badge
                        variant="outline"
                        className="gap-1 border-amber-400 bg-amber-100 text-amber-950"
                    >
                        <Archive className="size-3.5" aria-hidden />
                        Archived
                    </Badge>
                    <span className="font-medium">
                        This {recordLabel} is archived (read-only).
                    </span>
                </div>
                <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-amber-900">
                    {info?.deleted_at ? (
                        <span>Deleted on {info.deleted_at}</span>
                    ) : null}
                    {info?.deleted_by_name ? (
                        <span>By {info.deleted_by_name}</span>
                    ) : null}
                    {info?.remark ? <span>Reason: {info.remark}</span> : null}
                </div>
            </div>
            {backHref ? (
                <Button
                    asChild
                    variant="outline"
                    size="sm"
                    className="gap-1.5 bg-white"
                >
                    <Link href={backHref}>
                        <ArrowLeft className="size-3.5" aria-hidden />
                        {backLabel}
                    </Link>
                </Button>
            ) : null}
        </div>
    );
}
