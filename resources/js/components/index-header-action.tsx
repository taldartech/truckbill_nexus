import { Link } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';

/** Icon + text navigation button for register card headers. */
export function IndexHeaderAction({
    href,
    icon: Icon,
    primary = false,
    children,
}: {
    href: string;
    icon: LucideIcon;
    /** Green create action; other links use the outline style. */
    primary?: boolean;
    children: ReactNode;
}) {
    return (
        <Button
            asChild
            size="sm"
            variant={primary ? 'primary' : 'outline'}
            className="gap-1.5"
        >
            <Link href={href}>
                <Icon className="size-3.5" aria-hidden />
                {children}
            </Link>
        </Button>
    );
}
