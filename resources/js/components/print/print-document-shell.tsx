import type { ReactNode } from 'react';
import {
    printLayoutClass,
    printLayoutDataAttributes,
    type PrintTemplateProps,
} from '@/lib/print-template';
import { cn } from '@/lib/utils';

type Props = {
    children: ReactNode;
    printTemplate?: PrintTemplateProps | null;
    className?: string;
};

export function PrintDocumentShell({
    children,
    printTemplate,
    className,
}: Props) {
    return (
        <div
            className={cn(
                className,
                printTemplate ? printLayoutClass(printTemplate) : undefined,
            )}
            {...printLayoutDataAttributes(printTemplate)}
        >
            {children}
        </div>
    );
}
