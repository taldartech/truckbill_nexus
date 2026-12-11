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
    const paperSize = printTemplate?.paper_size;
    const orientation = printTemplate?.orientation;
    const pageRule =
        paperSize || orientation
            ? `@media print { @page { size: ${paperSize ?? 'A4'} ${orientation ?? 'portrait'}; } }`
            : null;

    return (
        <div
            className={cn(
                className,
                printTemplate ? printLayoutClass(printTemplate) : undefined,
            )}
            {...printLayoutDataAttributes(printTemplate)}
        >
            {pageRule ? <style>{pageRule}</style> : null}
            {children}
        </div>
    );
}
