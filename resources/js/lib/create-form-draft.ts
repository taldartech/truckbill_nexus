export const CREATE_FORM_DRAFT_PREFIX = 'truckbill.create-draft.v1';

export const CREATE_FORM_KEYS = {
    parties: 'branch.parties.create',
    drivers: 'branch.drivers.create',
    vehicles: 'branch.vehicles.create',
    stations: 'branch.stations.create',
    bankCash: 'branch.bank-cash.create',
    enquiries: 'branch.enquiries.create',
    lorryReceipts: 'branch.lorry-receipts.create',
    partloadBilties: 'branch.partload.bilties.create',
    partloadChallans: 'branch.partload.challans.create',
    partloadLoadingReports: 'branch.partload.loading-reports.create',
    partloadMainChallans: 'branch.partload.main-challans.create',
    partloadInwards: 'branch.partload.inwards.create',
    partloadDeliveryReceipts: 'branch.partload.delivery-receipts.create',
    lorryHires: 'branch.broker.lorry-hires.create',
    linkedBilties: 'branch.broker.linked-bilties.create',
    customInvoices: 'branch.broker.custom-invoices.create',
    ftlInvoices: 'branch.ftl-invoices.create',
    generalExpenses: 'branch.general-expenses.create',
    accountingVouchers: 'branch.accounting.vouchers.create',
} as const;

export type CreateFormKey =
    (typeof CREATE_FORM_KEYS)[keyof typeof CREATE_FORM_KEYS];

export type CreateFormDraftScope = {
    userId: string;
    companyId: string;
    branchId: string;
};

export type NamedFormFieldValue = string | boolean | string[];

export type NamedFormFields = Record<string, NamedFormFieldValue>;

export type CreateFormDraftRecord<T> = {
    version: 1;
    savedAt: string;
    data: T;
};

const CREATE_FORM_DRAFT_BASELINE_SUFFIX = ':baseline';

const DRAFT_IDENTITY_KEYS = new Set(['_key', 'pickup_key']);

const CREATE_FORM_DRAFT_MAX_AGE_MS = 7 * 24 * 60 * 60 * 1000;

const SKIPPED_FIELD_NAMES = new Set([
    '_token',
    '_method',
    'password',
    'password_confirmation',
    'current_password',
    'account_number',
    'bank_account_number',
    'bank_ifsc',
    'ifsc',
    'aadhaar',
    'aadhaar_number',
    'pan',
    'license_number',
    'gstin',
]);

function canUseLocalStorage(): boolean {
    return typeof window !== 'undefined' && typeof localStorage !== 'undefined';
}

export function buildCreateFormDraftKey(
    scope: CreateFormDraftScope,
    formKey: string,
    contextId?: string | null,
): string {
    const parts = [
        CREATE_FORM_DRAFT_PREFIX,
        scope.userId,
        scope.companyId,
        scope.branchId,
        formKey,
    ];

    const context = contextId?.trim() ?? '';
    if (context !== '') {
        parts.push(context);
    }

    return parts.join(':');
}

function isPlainObject(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

export function isBlankCreateFormDraftValue(value: unknown): boolean {
    if (value === null || value === undefined) {
        return true;
    }

    if (typeof value === 'string') {
        return value.trim() === '';
    }

    if (typeof value === 'boolean' || typeof value === 'number') {
        return false;
    }

    if (Array.isArray(value)) {
        return value.every(isBlankCreateFormDraftValue);
    }

    if (isPlainObject(value)) {
        return Object.entries(value).every(
            ([key, nested]) =>
                DRAFT_IDENTITY_KEYS.has(key) ||
                isBlankCreateFormDraftValue(nested),
        );
    }

    return false;
}

export function createFormDraftValuesEqual(
    left: unknown,
    right: unknown,
): boolean {
    if (left === right) {
        return true;
    }

    if (
        isBlankCreateFormDraftValue(left) &&
        isBlankCreateFormDraftValue(right)
    ) {
        return true;
    }

    if (Array.isArray(left) && Array.isArray(right)) {
        return (
            left.length === right.length &&
            left.every((item, index) =>
                createFormDraftValuesEqual(item, right[index]),
            )
        );
    }

    if (isPlainObject(left) && isPlainObject(right)) {
        const keys = new Set([...Object.keys(left), ...Object.keys(right)]);
        for (const key of keys) {
            if (DRAFT_IDENTITY_KEYS.has(key)) {
                continue;
            }
            if (!createFormDraftValuesEqual(left[key], right[key])) {
                return false;
            }
        }

        return true;
    }

    return false;
}

export function compactCreateFormDraftValue<T>(
    value: T,
    baseline?: unknown,
): T | undefined {
    if (baseline !== undefined && createFormDraftValuesEqual(value, baseline)) {
        return undefined;
    }

    if (
        isBlankCreateFormDraftValue(value) &&
        (baseline === undefined || isBlankCreateFormDraftValue(baseline))
    ) {
        return undefined;
    }

    if (Array.isArray(value)) {
        const baselineItems = Array.isArray(baseline) ? baseline : [];
        const compacted = value.map((item, index) => {
            const itemBaseline = baselineItems[index] ?? baselineItems[0];
            if (
                isBlankCreateFormDraftValue(item) &&
                (itemBaseline === undefined ||
                    isBlankCreateFormDraftValue(itemBaseline) ||
                    createFormDraftValuesEqual(item, itemBaseline))
            ) {
                return item;
            }

            return compactCreateFormDraftValue(item, itemBaseline) ?? item;
        });

        if (compacted.every(isBlankCreateFormDraftValue)) {
            return undefined;
        }

        return compacted as T;
    }

    if (isPlainObject(value)) {
        const baselineObject = isPlainObject(baseline) ? baseline : undefined;
        const compacted: Record<string, unknown> = {};
        for (const [key, nested] of Object.entries(value)) {
            if (DRAFT_IDENTITY_KEYS.has(key)) {
                continue;
            }

            const next = compactCreateFormDraftValue(
                nested,
                baselineObject?.[key],
            );
            if (next !== undefined) {
                compacted[key] = next;
            }
        }

        if (Object.keys(compacted).length === 0) {
            return undefined;
        }

        for (const key of DRAFT_IDENTITY_KEYS) {
            if (key in value) {
                compacted[key] = value[key];
            }
        }

        return compacted as T;
    }

    return value;
}

export function mergeCreateFormDraft<T>(fallback: T, restored: unknown): T {
    if (restored === undefined || restored === null) {
        return fallback;
    }

    if (Array.isArray(fallback)) {
        if (!Array.isArray(restored) || restored.length === 0) {
            return fallback;
        }

        const template = fallback[0];
        const merged = restored.map((item, index) => {
            const base = fallback[index] ?? template;
            return base === undefined ? item : mergeCreateFormDraft(base, item);
        });

        if (merged.length < fallback.length) {
            return [...merged, ...fallback.slice(merged.length)] as T;
        }

        return merged as T;
    }

    if (isPlainObject(fallback) && isPlainObject(restored)) {
        const merged: Record<string, unknown> = { ...fallback };
        for (const [key, value] of Object.entries(restored)) {
            if (isBlankCreateFormDraftValue(value)) {
                continue;
            }

            merged[key] =
                key in fallback
                    ? mergeCreateFormDraft(fallback[key], value)
                    : value;
        }

        return merged as T;
    }

    if (isBlankCreateFormDraftValue(restored)) {
        return fallback;
    }

    return restored as T;
}

function parseCreateFormDraftRecord<T>(
    key: string,
): CreateFormDraftRecord<T> | null {
    if (!canUseLocalStorage()) {
        return null;
    }

    try {
        const raw = localStorage.getItem(key);
        if (raw === null || raw === '') {
            return null;
        }

        const parsed = JSON.parse(raw) as CreateFormDraftRecord<T>;
        if (
            parsed === null ||
            typeof parsed !== 'object' ||
            parsed.version !== 1 ||
            parsed.data === undefined
        ) {
            return null;
        }

        const savedAt = Date.parse(parsed.savedAt);
        if (
            Number.isNaN(savedAt) ||
            Date.now() - savedAt > CREATE_FORM_DRAFT_MAX_AGE_MS
        ) {
            removeCreateFormDraft(key);
            return null;
        }

        return parsed;
    } catch {
        return null;
    }
}

function baselineStorageKey(key: string): string {
    return `${key}${CREATE_FORM_DRAFT_BASELINE_SUFFIX}`;
}

export function readCreateFormDraft<T>(key: string): T | null {
    const parsed = parseCreateFormDraftRecord<T>(key);
    if (parsed === null) {
        return null;
    }

    return (
        compactCreateFormDraftValue(
            parsed.data,
            readCreateFormDraftBaseline(key) ?? undefined,
        ) ?? null
    );
}

export function readCreateFormDraftBaseline(key: string): unknown {
    if (!canUseLocalStorage()) {
        return null;
    }

    try {
        const raw = localStorage.getItem(baselineStorageKey(key));
        if (raw === null || raw === '') {
            return null;
        }

        return JSON.parse(raw) as unknown;
    } catch {
        return null;
    }
}

export function writeCreateFormDraft<T>(
    key: string,
    data: T,
    baseline?: unknown,
): void {
    if (!canUseLocalStorage()) {
        return;
    }

    const compacted = compactCreateFormDraftValue(data, baseline);
    if (compacted === undefined) {
        removeCreateFormDraft(key);
        return;
    }

    const record: CreateFormDraftRecord<T> = {
        version: 1,
        savedAt: new Date().toISOString(),
        data: compacted,
    };

    try {
        localStorage.setItem(key, JSON.stringify(record));
        if (baseline !== undefined) {
            localStorage.setItem(
                baselineStorageKey(key),
                JSON.stringify(baseline),
            );
        }
    } catch {
        // Quota or private-mode failures must not break the form.
    }
}

export function removeCreateFormDraft(key: string): void {
    if (!canUseLocalStorage()) {
        return;
    }

    try {
        localStorage.removeItem(key);
        localStorage.removeItem(baselineStorageKey(key));
    } catch {
        // Ignore storage access failures.
    }
}

export function clearAllCreateFormDrafts(): void {
    if (!canUseLocalStorage()) {
        return;
    }

    try {
        const keys: string[] = [];
        for (let index = 0; index < localStorage.length; index += 1) {
            const key = localStorage.key(index);
            if (key !== null && key.startsWith(CREATE_FORM_DRAFT_PREFIX)) {
                keys.push(key);
            }
        }
        keys.forEach((key) => localStorage.removeItem(key));
    } catch {
        // Ignore storage access failures.
    }
}

function formElement(
    form: HTMLFormElement | string | null | undefined,
): HTMLFormElement | null {
    if (form instanceof HTMLFormElement) {
        return form;
    }

    if (
        typeof form === 'string' &&
        form !== '' &&
        typeof document !== 'undefined'
    ) {
        const element = document.getElementById(form);
        return element instanceof HTMLFormElement ? element : null;
    }

    return null;
}

function shouldSkipField(name: string, type: string): boolean {
    return (
        name === '' ||
        SKIPPED_FIELD_NAMES.has(name) ||
        type === 'file' ||
        type === 'submit' ||
        type === 'button' ||
        type === 'reset' ||
        type === 'image'
    );
}

export function snapshotNamedForm(
    form: HTMLFormElement | string | null | undefined,
): NamedFormFields {
    const element = formElement(form);
    if (element === null) {
        return {};
    }

    const fields: NamedFormFields = {};
    const elements = Array.from(element.elements);

    for (const node of elements) {
        if (
            !(
                node instanceof HTMLInputElement ||
                node instanceof HTMLSelectElement ||
                node instanceof HTMLTextAreaElement
            )
        ) {
            continue;
        }

        const name = node.name;
        const type =
            node instanceof HTMLInputElement
                ? node.type
                : node.tagName.toLowerCase();

        if (shouldSkipField(name, type)) {
            continue;
        }

        if (node instanceof HTMLInputElement && node.type === 'checkbox') {
            if (name.endsWith('[]')) {
                const current = fields[name];
                const values = Array.isArray(current) ? current : [];
                if (node.checked && node.value.trim() !== '') {
                    values.push(node.value);
                }
                if (values.length > 0) {
                    fields[name] = values;
                }
            } else {
                fields[name] = node.checked;
            }
            continue;
        }

        if (node instanceof HTMLInputElement && node.type === 'radio') {
            if (node.checked && node.value.trim() !== '') {
                fields[name] = node.value;
            }
            continue;
        }

        if (node instanceof HTMLSelectElement && node.multiple) {
            const selected = Array.from(node.selectedOptions)
                .map((option) => option.value)
                .filter((value) => value.trim() !== '');
            if (selected.length > 0) {
                fields[name] = selected;
            }
            continue;
        }

        if (node.value.trim() !== '') {
            fields[name] = node.value;
        }
    }

    return fields;
}

export function namedFormText(
    fields: NamedFormFields | null | undefined,
    name: string,
    fallback = '',
): string {
    const value = fields?.[name];
    return typeof value === 'string' && value.trim() !== '' ? value : fallback;
}

export function namedFormChecked(
    fields: NamedFormFields | null | undefined,
    name: string,
    fallback: boolean,
): boolean {
    const value = fields?.[name];
    return typeof value === 'boolean' ? value : fallback;
}
