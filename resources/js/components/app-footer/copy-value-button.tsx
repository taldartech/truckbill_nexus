import { Check, Copy } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { useClipboard } from '@/hooks/use-clipboard';
import { cn } from '@/lib/utils';

type CopyValueButtonProps = {
    value: string;
    label: string;
    className?: string;
};

export function CopyValueButton({
    value,
    label,
    className,
}: CopyValueButtonProps) {
    const [, copy] = useClipboard();
    const [copied, setCopied] = useState(false);

    useEffect(() => {
        if (!copied) {
            return undefined;
        }

        const timeoutId = window.setTimeout(() => setCopied(false), 2000);

        return () => window.clearTimeout(timeoutId);
    }, [copied]);

    return (
        <Button
            type="button"
            variant="outline"
            size="sm"
            className={cn('shrink-0 bg-white', className)}
            title={label}
            onClick={() => {
                void copy(value).then((ok) => {
                    if (ok) {
                        setCopied(true);
                    }
                });
            }}
        >
            {copied ? <Check /> : <Copy />}
            <span>{copied ? 'Copied' : 'Copy'}</span>
        </Button>
    );
}
