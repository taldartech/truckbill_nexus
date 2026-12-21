import { Tags } from 'lucide-react';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationSection,
} from '@/components/form-confirmation/confirmation-layout';
import {
    QuickAddField,
    QuickAddGrid,
    QuickAddSheet,
} from '@/components/quick-add-sheet';
import { Input } from '@/components/ui/input';
import { useQuickAddRequest } from '@/hooks/use-quick-add-request';
import { titleCaseMasterLabel } from '@/lib/master-labels';
import { useState } from 'react';

export type QuickCreatedCatalogueItem = {
    id: string;
    name: string;
    code?: string | null;
    hsn_code?: string | null;
    system_key?: string | null;
};

type Draft = {
    name: string;
    code: string;
    hsn_code: string;
};

const EMPTY: Draft = {
    name: '',
    code: '',
    hsn_code: '',
};

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    storeUrl: string;
    usesCode?: boolean;
    usesHsn?: boolean;
    sheetDescription?: string;
    onCreated: (item: QuickCreatedCatalogueItem) => void;
};

function parseCreatedItem(json: unknown): QuickCreatedCatalogueItem | null {
    if (!json || typeof json !== 'object') {
        return null;
    }

    const payload = json as {
        data?: QuickCreatedCatalogueItem;
    };

    if (!payload.data?.id || !payload.data.name) {
        return null;
    }

    return {
        id: payload.data.id,
        name: payload.data.name,
        code: payload.data.code ?? null,
        hsn_code: payload.data.hsn_code ?? null,
        system_key: payload.data.system_key ?? null,
    };
}

/**
 * Owner catalogue quick-create (Goods Type, Package Type, Truck Type, Document Type, etc.).
 */
export function QuickCreateCatalogueSheet({
    open,
    onOpenChange,
    title,
    storeUrl,
    usesCode = false,
    usesHsn = false,
    sheetDescription = 'Create a catalogue item without leaving this form.',
    onCreated,
}: Props) {
    const [draft, setDraft] = useState<Draft>(EMPTY);
    const [formError, setFormError] = useState<string | null>(null);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const request = useQuickAddRequest(title.toLowerCase());

    const reset = () => {
        setDraft(EMPTY);
        setFormError(null);
        setConfirmOpen(false);
        request.reset();
    };

    const handleOpenChange = (next: boolean) => {
        if (!next) {
            reset();
        }
        onOpenChange(next);
    };

    const update = <K extends keyof Draft>(key: K, value: Draft[K]) => {
        setDraft((current) => ({ ...current, [key]: value }));
    };

    const openConfirm = () => {
        setFormError(null);
        request.reset();
        if (draft.name.trim() === '') {
            setFormError('Name is required.');
            return;
        }
        if (usesCode && draft.code.trim() === '') {
            setFormError('Code is required.');
            return;
        }
        setConfirmOpen(true);
    };

    const submit = async () => {
        const payload: Record<string, string> = {
            name: draft.name.trim(),
        };
        if (usesCode) {
            payload.code = draft.code.trim();
        }
        if (usesHsn && draft.hsn_code.trim() !== '') {
            payload.hsn_code = draft.hsn_code.trim();
        }

        const created = await request.create(
            storeUrl,
            payload,
            parseCreatedItem,
        );
        if (created) {
            onCreated(created);
            handleOpenChange(false);
        }
    };

    return (
        <>
            <QuickAddSheet
                open={open}
                onOpenChange={handleOpenChange}
                title={`Add ${title}`}
                description={sheetDescription}
                size="compact"
                onSubmit={openConfirm}
                submitLabel={`Create ${title}`}
                processing={request.processing}
                formError={formError ?? request.failure?.message}
            >
                <QuickAddGrid
                    cols={usesCode || usesHsn ? 2 : 1}
                    className={
                        usesCode || usesHsn ? '@sm:grid-cols-[1fr_9rem]' : ''
                    }
                >
                    <QuickAddField
                        label="Name"
                        htmlFor="catalogue-name"
                        required
                        error={request.fieldErrors.name}
                    >
                        <Input
                            id="catalogue-name"
                            value={draft.name}
                            onChange={(event) =>
                                update('name', event.target.value)
                            }
                            autoFocus
                        />
                    </QuickAddField>

                    {usesCode ? (
                        <QuickAddField
                            label="Code"
                            htmlFor="catalogue-code"
                            required
                            error={request.fieldErrors.code}
                        >
                            <Input
                                id="catalogue-code"
                                value={draft.code}
                                onChange={(event) =>
                                    update('code', event.target.value)
                                }
                            />
                        </QuickAddField>
                    ) : null}
                    {usesHsn ? (
                        <QuickAddField
                            label="HSN Code"
                            htmlFor="catalogue-hsn"
                            error={request.fieldErrors.hsn_code}
                        >
                            <Input
                                id="catalogue-hsn"
                                value={draft.hsn_code}
                                inputMode="numeric"
                                onChange={(event) =>
                                    update('hsn_code', event.target.value)
                                }
                            />
                        </QuickAddField>
                    ) : null}
                </QuickAddGrid>
            </QuickAddSheet>

            <ConfirmationDialog
                open={confirmOpen}
                onOpenChange={setConfirmOpen}
                tone="create"
                size="compact"
                title={`Confirm ${titleCaseMasterLabel(title)}`}
                description="Create this catalogue item and select it on the form."
                processing={request.processing}
                error={
                    request.failure ? (
                        <ConfirmationErrorSummary
                            subject={`The ${title.toLowerCase()}`}
                            errors={request.failure.messages}
                        />
                    ) : undefined
                }
                onConfirm={() => {
                    void submit();
                }}
            >
                <ConfirmationSection
                    title={titleCaseMasterLabel(title)}
                    icon={Tags}
                    tone="business"
                >
                    <ConfirmationInfoGrid
                        items={[
                            {
                                label: 'Name',
                                value: draft.name.trim(),
                                span: usesCode ? undefined : 'full',
                            },
                            {
                                label: 'Code',
                                value: usesCode ? draft.code.trim() : null,
                            },
                            {
                                label: 'HSN Code',
                                value: usesHsn
                                    ? draft.hsn_code.trim() || '—'
                                    : null,
                            },
                        ]}
                    />
                </ConfirmationSection>
            </ConfirmationDialog>
        </>
    );
}
