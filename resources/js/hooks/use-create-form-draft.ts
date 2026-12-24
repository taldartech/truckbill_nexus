import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import {
    buildCreateFormDraftKey,
    readCreateFormDraft,
    readCreateFormDraftBaseline,
    removeCreateFormDraft,
    writeCreateFormDraft,
    type CreateFormDraftScope,
} from '@/lib/create-form-draft';

const AUTOSAVE_DELAY_MS = 250;

type SharedDraftPage = {
    auth?: { user?: { id?: number | string | null } | null };
    workspace?: {
        active_company_id?: string | null;
        active_branch_id?: string | null;
    } | null;
};

function scopeFromPage(page: SharedDraftPage): CreateFormDraftScope | null {
    const userId = page.auth?.user?.id;
    const companyId = page.workspace?.active_company_id;
    const branchId = page.workspace?.active_branch_id;

    if (
        userId === undefined ||
        userId === null ||
        companyId === null ||
        companyId === undefined ||
        companyId === '' ||
        branchId === null ||
        branchId === undefined ||
        branchId === ''
    ) {
        return null;
    }

    return {
        userId: String(userId),
        companyId,
        branchId,
    };
}

export function useRestoredCreateFormDraft<T>(
    enabled: boolean,
    formKey: string,
    contextId?: string | null,
): T | null {
    const page = usePage<SharedDraftPage>().props;
    const restoredRef = useRef<T | null | undefined>(undefined);

    if (restoredRef.current === undefined) {
        const scope = enabled ? scopeFromPage(page) : null;
        restoredRef.current =
            scope === null
                ? null
                : readCreateFormDraft<T>(
                      buildCreateFormDraftKey(scope, formKey, contextId),
                  );
    }

    return restoredRef.current ?? null;
}

type UseCreateFormDraftAutosaveOptions<T> = {
    enabled: boolean;
    formKey: string;
    contextId?: string | null;
    formId?: string;
    getSnapshot: () => T;
    getDefaults?: () => T;
    watch: unknown;
};

export function useCreateFormDraftAutosave<T>({
    enabled,
    formKey,
    contextId,
    formId,
    getSnapshot,
    getDefaults,
    watch,
}: UseCreateFormDraftAutosaveOptions<T>): {
    storageKey: string | null;
    submittedSuccessfully: boolean;
    markSubmittedSuccessfully: () => void;
    clearDraft: () => void;
    clearDraftAndReload: () => void;
    clearDraftAndResume: () => void;
} {
    const page = usePage<SharedDraftPage>().props;
    const scope = enabled ? scopeFromPage(page) : null;
    const storageKey =
        scope === null
            ? null
            : buildCreateFormDraftKey(scope, formKey, contextId);
    const getSnapshotRef = useRef(getSnapshot);
    getSnapshotRef.current = getSnapshot;
    const getDefaultsRef = useRef(getDefaults);
    getDefaultsRef.current = getDefaults;
    const submittedRef = useRef(false);
    const skipNextSaveRef = useRef(true);
    const baselineRef = useRef<unknown>(undefined);
    const hadDraftOnMountRef = useRef<boolean | undefined>(undefined);
    const [submittedSuccessfully, setSubmittedSuccessfully] = useState(false);

    if (hadDraftOnMountRef.current === undefined) {
        hadDraftOnMountRef.current =
            storageKey === null
                ? false
                : readCreateFormDraft(storageKey) !== null;
        if (storageKey !== null) {
            baselineRef.current =
                readCreateFormDraftBaseline(storageKey) ?? undefined;
        }
    }

    const resolveBaseline = (): unknown => {
        if (getDefaultsRef.current) {
            return getDefaultsRef.current();
        }

        return baselineRef.current;
    };

    const persist = (force = false): void => {
        if (
            !enabled ||
            storageKey === null ||
            submittedRef.current ||
            (!force && skipNextSaveRef.current)
        ) {
            return;
        }

        writeCreateFormDraft(
            storageKey,
            getSnapshotRef.current(),
            resolveBaseline(),
        );
    };

    useEffect(() => {
        if (!enabled || storageKey === null) {
            return;
        }

        skipNextSaveRef.current = true;
        const readyTimer = window.setTimeout(() => {
            if (
                baselineRef.current === undefined &&
                getDefaultsRef.current === undefined &&
                hadDraftOnMountRef.current !== true
            ) {
                baselineRef.current = getSnapshotRef.current();
            }
            skipNextSaveRef.current = false;
        }, 0);

        return () => {
            window.clearTimeout(readyTimer);
        };
    }, [enabled, storageKey]);

    const watchKey = JSON.stringify(watch);

    useEffect(() => {
        if (!enabled || storageKey === null || submittedSuccessfully) {
            return;
        }

        const timer = window.setTimeout(() => {
            persist();
        }, AUTOSAVE_DELAY_MS);

        return () => {
            window.clearTimeout(timer);
        };
        // snapshot is serialized by the caller and compared by value below.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [enabled, storageKey, submittedSuccessfully, watchKey]);

    useEffect(() => {
        if (!enabled || storageKey === null) {
            return;
        }

        const form =
            formId !== undefined && formId !== ''
                ? document.getElementById(formId)
                : null;

        const onFormEvent = (): void => {
            persist();
        };
        const onPageHide = (): void => {
            persist(true);
        };

        form?.addEventListener('input', onFormEvent);
        form?.addEventListener('change', onFormEvent);
        window.addEventListener('pagehide', onPageHide);
        const stopInertia = router.on('before', () => {
            persist(true);
        });

        return () => {
            form?.removeEventListener('input', onFormEvent);
            form?.removeEventListener('change', onFormEvent);
            window.removeEventListener('pagehide', onPageHide);
            stopInertia();
        };
        // persist reads refs; rebind when the storage key or form id changes.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [enabled, storageKey, formId]);

    const markSubmittedSuccessfully = (): void => {
        submittedRef.current = true;
        setSubmittedSuccessfully(true);
        if (storageKey !== null) {
            removeCreateFormDraft(storageKey);
        }
    };

    const clearDraft = (): void => {
        submittedRef.current = true;
        if (storageKey !== null) {
            removeCreateFormDraft(storageKey);
        }
    };

    const clearDraftAndReload = (): void => {
        clearDraft();
        window.location.reload();
    };

    const clearDraftAndResume = (): void => {
        if (storageKey !== null) {
            removeCreateFormDraft(storageKey);
        }
        submittedRef.current = false;
        skipNextSaveRef.current = true;
        setSubmittedSuccessfully(false);
        window.setTimeout(() => {
            skipNextSaveRef.current = false;
        }, 0);
    };

    return {
        storageKey,
        submittedSuccessfully,
        markSubmittedSuccessfully,
        clearDraft,
        clearDraftAndReload,
        clearDraftAndResume,
    };
}
