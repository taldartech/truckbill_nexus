import type { ReactNode } from 'react';

/** Compact totals strip shown between a register's filters and its table. */
export function IndexStats({
    items,
}: {
    items: Array<{ label: string; value: ReactNode }>;
}) {
    return (
        <dl className="grid grid-cols-2 gap-x-6 gap-y-3 border-b border-[#e5e7eb] px-3 py-3 sm:flex sm:flex-wrap sm:gap-x-12 sm:px-4">
            {items.map((item) => (
                <div key={item.label} className="min-w-0 sm:min-w-20">
                    <dt className="text-xs text-muted-foreground">
                        {item.label}
                    </dt>
                    <dd className="mt-0.5 text-base font-semibold tabular-nums">
                        {item.value}
                    </dd>
                </div>
            ))}
        </dl>
    );
}
