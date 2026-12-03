import type { ComponentProps } from 'react';
import LorryReceiptPrint from '@/pages/branch/lorry-receipts/print';
import { withLegacyPartloadLayoutVariant } from '@/lib/print-template';

type Props = ComponentProps<typeof LorryReceiptPrint>;

export default function PartloadBiltyPrint(props: Props) {
    const printTemplate = withLegacyPartloadLayoutVariant(props.printTemplate);

    return <LorryReceiptPrint {...props} printTemplate={printTemplate} />;
}
