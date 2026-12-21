import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export function GoodsHsnField({
    id,
    hsnCode,
}: {
    id: string;
    hsnCode?: string | null;
}) {
    const code = hsnCode?.trim() ?? '';
    if (code === '') {
        return null;
    }

    return (
        <div className="space-y-1">
            <Label htmlFor={id} className="text-xs">
                HSN Code
            </Label>
            <Input
                id={id}
                className="h-9 bg-muted/40"
                value={code}
                readOnly
                tabIndex={-1}
            />
        </div>
    );
}
