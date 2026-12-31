import { getCsrfToken } from '@/lib/csrf';

export type ImportKind = 'fuel' | 'fastag';

export type KindOption = { value: ImportKind; label: string; template: string };

export type Option = { id: string; label: string };

export type RowStatus =
    | 'valid'
    | 'invalid'
    | 'duplicate'
    | 'potential_duplicate'
    | 'unmatched'
    | 'imported'
    | 'failed';

export type FieldKey =
    | 'transaction_date'
    | 'transaction_time'
    | 'vehicle'
    | 'litres'
    | 'rate'
    | 'amount'
    | 'reference'
    | 'location'
    | 'vendor_due';

export type ImportField = { key: FieldKey; label: string; required: boolean };

export type ColumnMap = Partial<Record<FieldKey, number>>;

export type RowSource = Partial<
    Record<FieldKey | 'vehicle_id' | 'trip_id' | 'vendor_party_id', string>
>;

export type ImportRow = {
    id: string;
    row_number: number;
    status: RowStatus;
    errors: string[];
    vehicle_id: string | null;
    trip_id: string | null;
    transacted_at: string | null;
    vehicle_number: string;
    amount: string | null;
    litres: string | null;
    rate: string | null;
    reference: string;
    location: string;
    vendor_party_id: string | null;
    vendor_name: string | null;
    vendor_due: boolean;
    later_change: 'edited' | 'deleted' | null;
    trip_label: string | null;
    trip_options: Option[];
    source: RowSource;
};

export type ImportBatch = {
    id: string;
    kind: ImportKind;
    status: 'uploaded' | 'previewed' | 'processing' | 'completed' | 'failed';
    filename: string;
    header_row: number;
    headers: string[];
    column_map: ColumnMap;
    date_format: 'auto' | 'dmy' | 'mdy';
    vehicle_id: string | null;
    statement_date: string | null;
    statement_date_to: string | null;
    paid_from_bank_cash_account_id: string | null;
    vendor_party_id: string | null;
    mapping_error: string | null;
    fields: ImportField[];
    summary: {
        total: number;
        valid: number;
        invalid: number;
        duplicate: number;
        unmatched: number;
        imported: number;
        failed: number;
        skipped: number;
        other_dates: number;
        total_amount: string | null;
        imported_amount: string | null;
        current_amount: string | null;
    };
};

export type ImportPreview = { batch: ImportBatch; rows: ImportRow[] };

export type RowChanges = Partial<
    Record<
        | 'transaction_date'
        | 'litres'
        | 'rate'
        | 'amount'
        | 'reference'
        | 'location'
        | 'vendor_due'
        | 'vendor_party_id'
        | 'vehicle_id'
        | 'trip_id',
        string | null
    >
>;

export const STATUS_LABEL: Record<RowStatus, string> = {
    valid: 'Ready',
    invalid: 'Invalid',
    duplicate: 'Duplicate',
    potential_duplicate: 'Possible duplicate',
    unmatched: 'Unmatched',
    imported: 'Imported',
    failed: 'Failed',
};

/** The current total when later edits or deletions changed the imported amount. */
export function changedTotal(
    imported: string | null,
    current: string | null,
): string | null {
    return imported !== null &&
        current !== null &&
        Number(imported) !== Number(current)
        ? current
        : null;
}

export function isEditable(row: ImportRow): boolean {
    return row.status !== 'imported';
}

export function isSelectable(row: ImportRow): boolean {
    return (
        row.status === 'valid' ||
        (row.status === 'imported' && row.later_change === 'deleted') ||
        row.status === 'potential_duplicate' ||
        row.status === 'failed'
    );
}

export class ImportRequestError extends Error {
    constructor(readonly messages: string[]) {
        super(messages[0] ?? 'Something went wrong.');
    }
}

export function errorMessages(error: unknown): string[] {
    return error instanceof ImportRequestError
        ? error.messages
        : ['Could not reach the server. Check your connection and try again.'];
}

export async function importRequest(
    url: string,
    contextVersion: number | undefined,
    method: 'GET' | 'POST' | 'PATCH' = 'GET',
    body?: FormData | Record<string, unknown>,
): Promise<ImportPreview> {
    const headers = new Headers({
        Accept: 'application/json',
        'X-CSRF-TOKEN': getCsrfToken(),
        'X-Requested-With': 'XMLHttpRequest',
    });
    if (contextVersion !== undefined) {
        headers.set('X-Workspace-Context-Version', String(contextVersion));
    }
    if (body !== undefined && !(body instanceof FormData)) {
        headers.set('Content-Type', 'application/json');
    }

    const init: RequestInit = { method, headers, credentials: 'same-origin' };
    if (body !== undefined) {
        init.body = body instanceof FormData ? body : JSON.stringify(body);
    }

    const response = await fetch(url, init);
    const payload: unknown = await response.json().catch(() => null);

    if (!response.ok || payload === null) {
        const data = (payload ?? {}) as {
            message?: string;
            errors?: Record<string, string[]>;
        };
        const fieldErrors = Object.values(data.errors ?? {}).flat();
        throw new ImportRequestError(
            fieldErrors.length > 0
                ? fieldErrors
                : [data.message || 'The request could not be completed.'],
        );
    }

    return payload as ImportPreview;
}
