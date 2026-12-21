export const TRUCKBILL_PRINT_BRAND_TEXT =
    'Digitally Managed by TruckBill (www.truckbill.in)';

export function TruckBillPrintBrand({ className }: { className?: string }) {
    return (
        <p
            className={`mt-1 text-right text-[7px] leading-none font-medium tracking-tight text-slate-500 ${className ?? ''}`}
        >
            {TRUCKBILL_PRINT_BRAND_TEXT}
        </p>
    );
}
