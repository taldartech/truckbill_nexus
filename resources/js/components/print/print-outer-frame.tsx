import type { ReactNode } from 'react';
import { TruckBillPrintBrand } from '@/components/print/truckbill-print-brand';

type Props = {
    children: ReactNode;
    className?: string;
};

export function PrintOuterFrame({ children, className }: Props) {
    return (
        <div
            className={`break-inside-avoid border border-black bg-white px-1 pt-1 pb-0.5 text-black ${className ?? ''}`}
        >
            {children}
            <TruckBillPrintBrand />
        </div>
    );
}
