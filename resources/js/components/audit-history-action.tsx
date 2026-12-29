import { router } from '@inertiajs/react';
import { FileSearch } from 'lucide-react';
import { AppIconAction } from '@/components/app-icon-action';
import { leaveBranch as leaveBranchContext } from '@/routes/workspace/context';

/**
 * Owner audit is blocked while a Branch Panel session is active.
 * View Audit History therefore exits the branch, then opens the filtered Owner audit.
 */
export function AuditHistoryAction({ href }: { href: string }) {
    return (
        <AppIconAction
            icon={FileSearch}
            label="View Audit History"
            variant="secondary"
            size="sm"
            onClick={() => {
                router.post(leaveBranchContext.url(), { intended: href });
            }}
        />
    );
}
