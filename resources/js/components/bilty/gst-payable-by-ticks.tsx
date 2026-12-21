type GstPayableByOption = {
    key: string;
    label: string;
    ticked: boolean;
};

export function GstPayableByTicks({
    applicable,
    options,
    className,
}: {
    applicable?: boolean;
    options?: GstPayableByOption[] | null;
    className?: string;
}) {
    if (!applicable || !options?.length) {
        return null;
    }

    return (
        <div className={className}>
            <span className="font-bold">GST PAYABLE BY</span>
            <div className="mt-1 flex flex-wrap gap-x-4 gap-y-1">
                {options.map((option) => (
                    <span key={option.key} className="whitespace-nowrap">
                        {option.label} {option.ticked ? '☑' : '☐'}
                    </span>
                ))}
            </div>
        </div>
    );
}
