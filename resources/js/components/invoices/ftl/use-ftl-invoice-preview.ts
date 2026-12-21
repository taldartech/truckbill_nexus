import { useHttp } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import type { FtlCharge, FtlDeduction, FtlTotals } from './types';

type PreviewRequest = {
    billing_customer_party_id: string;
    lorry_receipt_ids: string[];
    trip_route_leg_ids: string[];
    invoice_id: string | null;
    charges: FtlCharge[];
    deductions: FtlDeduction[];
};

type PreviewResponse = { totals: FtlTotals };

type SettledPreview = {
    key: string;
    totals: FtlTotals | null;
    error: string | null;
};

const PREVIEW_DEBOUNCE_MS = 250;

/**
 * Server-authoritative invoice amounts for the current selection (Rules §10). The browser never
 * recomputes GST or totals; it only shows the latest settled preview for the exact selection.
 */
export function useFtlInvoicePreview({
    url,
    customerId,
    lorryReceiptIds,
    tripRouteLegIds = [],
    invoiceId,
    charges = [],
    deductions = [],
}: {
    url: string;
    customerId: string | null;
    lorryReceiptIds: string[];
    tripRouteLegIds?: string[];
    invoiceId: string | null;
    charges?: FtlCharge[];
    deductions?: FtlDeduction[];
}): { totals: FtlTotals | null; loading: boolean; error: string | null } {
    const [settled, setSettled] = useState<SettledPreview | null>(null);
    const { transform, post, cancel } = useHttp<
        Record<string, never>,
        PreviewResponse
    >({});

    const ids = useMemo(() => [...lorryReceiptIds].sort(), [lorryReceiptIds]);
    const legIds = useMemo(
        () => [...tripRouteLegIds].sort(),
        [tripRouteLegIds],
    );
    const key = JSON.stringify([
        customerId,
        invoiceId,
        ids,
        legIds,
        charges,
        deductions,
    ]);
    const enabled =
        customerId !== null && (ids.length > 0 || legIds.length > 0);

    useEffect(() => {
        if (!enabled || customerId === null) {
            return undefined;
        }

        const payload: PreviewRequest = {
            billing_customer_party_id: customerId,
            lorry_receipt_ids: ids,
            trip_route_leg_ids: legIds,
            invoice_id: invoiceId,
            charges,
            deductions,
        };
        const failed = (message: string) =>
            setSettled({ key, totals: null, error: message });

        const timer = window.setTimeout(() => {
            transform(() => payload);
            void post(url, {
                onSuccess: (response) =>
                    setSettled({ key, totals: response.totals, error: null }),
                onError: (errors) => {
                    const first = Object.values(errors)[0];
                    failed(
                        typeof first === 'string'
                            ? first
                            : 'The selected Bilties could not be priced.',
                    );
                },
                onHttpException: () => {
                    failed('Unable to calculate the invoice amounts.');

                    return false;
                },
                onNetworkError: () => {
                    failed(
                        'Unable to reach the server to calculate the invoice amounts.',
                    );

                    return false;
                },
            });
        }, PREVIEW_DEBOUNCE_MS);

        return () => {
            window.clearTimeout(timer);
            cancel();
        };
        // `key` captures the customer, invoice and the exact selection.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key, enabled, url]);

    if (!enabled) {
        return { totals: null, loading: false, error: null };
    }

    const current = settled?.key === key ? settled : null;

    return {
        totals: current?.totals ?? null,
        loading: current === null,
        error: current?.error ?? null,
    };
}
