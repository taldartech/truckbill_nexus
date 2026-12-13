import type { ReactNode } from 'react';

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
            <div className="mt-0.5 text-right text-[7px] leading-none font-bold text-slate-600">
                Digitally Managed by TruckBill (www.truckbill.in)
            </div>
        </div>
    );
}
