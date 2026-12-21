export function TruckBillPrintBrand({ className }: { className?: string }) {
    return (
        <div
            className={`mt-0.5 flex items-center justify-end ${className ?? ''}`}
        >
            <img
                src="/brand/truckbill-logo.png"
                alt="TruckBill"
                className="h-[11px] w-auto max-w-[42px] object-contain opacity-85"
            />
        </div>
    );
}
