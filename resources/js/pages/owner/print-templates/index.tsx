import { Head, Link, router, usePage } from '@inertiajs/react';
import { Eye, FileText, Save } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import { ConfirmationInfoGrid } from '@/components/form-confirmation/confirmation-layout';
import { useConfirmationVisit } from '@/components/form-confirmation/use-confirmation-visit';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { cn } from '@/lib/utils';

const textareaClass =
    'min-h-28 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

type TemplateOption = {
    key: string;
    name: string;
    description: string;
    paper_size: string;
    orientation: string;
    supported_paper_sizes: string[];
    supported_orientations: string[];
    preview_tone: string;
};

type CopyConfig = {
    key: string;
    label: string;
    mandatory: boolean;
    enabled: boolean;
    show_freight: boolean;
};

type DocumentRow = {
    document_type: string;
    label: string;
    description: string;
    default_template: string;
    branch_overridable?: boolean;
    supports_copy_config: boolean;
    supports_freight_visibility: boolean;
    templates: TemplateOption[];
    resolved: {
        template_key: string;
        template_name: string;
        paper_size: string;
        orientation: string;
        copies: CopyConfig[];
        copy_count: number;
        resolution: string;
    };
    is_mixed?: boolean;
    company_summaries?: Array<{
        company: string;
        template_name: string;
        paper_size: string;
        orientation: string;
    }>;
    applicable_company_count: number;
    applicable_company_names: string[];
};

type DraftState = {
    template_key: string;
    paper_size: string;
    orientation: string;
    copies: CopyConfig[];
    options?: {
        show_invocation?: boolean;
        show_logo_watermark?: boolean;
        show_company_logo?: boolean;
    };
};

type Props = {
    mode: 'single' | 'all';
    company: { id: string; name: string; status: string } | null;
    branch?: { id: string; name: string } | null;
    branchOptions?: Array<{ id: string; name: string }>;
    companyOptions: Array<{ id: string; name: string }>;
    documents: DocumentRow[];
    invoiceTerms?: {
        invoice_terms_enabled: boolean;
        invoice_terms: string;
        invoice_print_phone: string;
        invoice_print_email: string;
    } | null;
    links: {
        index: string;
        store: string;
        reset?: string;
        save_all: string;
        set_all_default: string;
        preview: string;
        invoice_terms?: string;
        companies: string;
    };
    canManage: boolean;
};

type FlashPageProps = {
    flash?: { success?: string | null };
    errors?: Record<string, string>;
};

const RESOLUTION_LABEL: Record<string, string> = {
    branch_override: 'Branch override',
    company_default: 'Inherited from company',
    system_default: 'System default',
};

function resolutionLabel(resolution: string, branchSelected: boolean): string {
    if (!branchSelected && resolution === 'company_default') {
        return 'Company configuration';
    }

    if (!branchSelected && resolution === 'branch_override') {
        return 'Branch override';
    }

    if (branchSelected && resolution === 'company_default') {
        return 'Inherited from company';
    }

    if (branchSelected && resolution === 'system_default') {
        return 'Inherited from system default';
    }

    return RESOLUTION_LABEL[resolution] ?? resolution;
}

function initialDraft(doc: DocumentRow): DraftState {
    return {
        template_key: doc.resolved.template_key,
        paper_size: doc.resolved.paper_size,
        orientation: doc.resolved.orientation,
        copies: doc.resolved.copies.map((c) => ({ ...c })),
        options: {
            show_invocation:
                (
                    doc.resolved as {
                        options?: { show_invocation?: boolean };
                    }
                ).options?.show_invocation ?? true,
            show_logo_watermark:
                (
                    doc.resolved as {
                        options?: { show_logo_watermark?: boolean };
                    }
                ).options?.show_logo_watermark ?? true,
            show_company_logo:
                (
                    doc.resolved as {
                        options?: { show_company_logo?: boolean };
                    }
                ).options?.show_company_logo ?? true,
        },
    };
}

function isDraftEqual(a: DraftState, b: DraftState): boolean {
    if (
        a.template_key !== b.template_key ||
        a.paper_size !== b.paper_size ||
        a.orientation !== b.orientation ||
        a.copies.length !== b.copies.length ||
        Boolean(a.options?.show_invocation) !==
            Boolean(b.options?.show_invocation) ||
        Boolean(a.options?.show_logo_watermark) !==
            Boolean(b.options?.show_logo_watermark) ||
        Boolean(a.options?.show_company_logo) !==
            Boolean(b.options?.show_company_logo)
    ) {
        return false;
    }

    return a.copies.every((copy, index) => {
        const other = b.copies[index];
        return (
            other !== undefined &&
            copy.key === other.key &&
            copy.enabled === other.enabled &&
            copy.show_freight === other.show_freight
        );
    });
}

export default function OwnerPrintTemplatesIndex({
    mode,
    company,
    branch = null,
    branchOptions = [],
    companyOptions,
    documents,
    invoiceTerms = null,
    links,
    canManage,
}: Props) {
    const { flash, errors } = usePage<FlashPageProps>().props;
    const visit = useConfirmationVisit();

    const [selectedCompanyId, setSelectedCompanyId] = useState(
        company?.id ?? '',
    );
    const [drafts, setDrafts] = useState<Record<string, DraftState>>(() =>
        Object.fromEntries(
            documents.map((doc) => [doc.document_type, initialDraft(doc)]),
        ),
    );
    const [confirmDoc, setConfirmDoc] = useState<DocumentRow | null>(null);
    const [confirmSaveAll, setConfirmSaveAll] = useState(false);
    const [confirmSetAllDefault, setConfirmSetAllDefault] = useState(false);
    const [previewDoc, setPreviewDoc] = useState<DocumentRow | null>(null);
    const [previewCopyKey, setPreviewCopyKey] = useState<string>('');
    const [previewWithFreight, setPreviewWithFreight] = useState<boolean>(true);
    const [localError, setLocalError] = useState<string | null>(null);
    const [termsEnabled, setTermsEnabled] = useState(
        invoiceTerms?.invoice_terms_enabled ?? false,
    );
    const [termsText, setTermsText] = useState(
        invoiceTerms?.invoice_terms ?? '',
    );
    const [termsPhone, setTermsPhone] = useState(
        invoiceTerms?.invoice_print_phone ?? '',
    );
    const [termsEmail, setTermsEmail] = useState(
        invoiceTerms?.invoice_print_email ?? '',
    );
    const [savingTerms, setSavingTerms] = useState(false);

    useEffect(() => {
        setDrafts(
            Object.fromEntries(
                documents.map((doc) => [doc.document_type, initialDraft(doc)]),
            ),
        );
    }, [documents]);

    useEffect(() => {
        setTermsEnabled(invoiceTerms?.invoice_terms_enabled ?? false);
        setTermsText(invoiceTerms?.invoice_terms ?? '');
        setTermsPhone(invoiceTerms?.invoice_print_phone ?? '');
        setTermsEmail(invoiceTerms?.invoice_print_email ?? '');
    }, [invoiceTerms]);

    useEffect(() => {
        if (!previewDoc) {
            return;
        }
        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                setPreviewDoc(null);
            }
        };
        window.addEventListener('keydown', handleKeyDown, true);
        return () => window.removeEventListener('keydown', handleKeyDown, true);
    }, [previewDoc]);

    const handleCompanyChange = (nextCompanyId: string) => {
        setSelectedCompanyId(nextCompanyId);
        router.get(
            links.index,
            nextCompanyId !== '' ? { company: nextCompanyId } : {},
            { preserveState: false, replace: true },
        );
    };

    const handleBranchChange = (nextBranchId: string) => {
        if (!company) {
            return;
        }

        router.get(
            links.index,
            {
                company: company.id,
                ...(nextBranchId !== '' ? { branch: nextBranchId } : {}),
            },
            { preserveState: false, replace: true },
        );
    };

    const getDraft = (doc: DocumentRow): DraftState =>
        drafts[doc.document_type] ?? initialDraft(doc);

    const isDocDirty = (doc: DocumentRow): boolean =>
        Boolean(doc.is_mixed) ||
        !isDraftEqual(getDraft(doc), initialDraft(doc));

    const hasAnyDirtyDoc = useMemo(
        () => documents.some((doc) => isDocDirty(doc)),
        [documents, drafts],
    );

    const updateDraft = (
        doc: DocumentRow,
        updater: (prev: DraftState) => DraftState,
    ) => {
        setLocalError(null);
        setDrafts((prev) => ({
            ...prev,
            [doc.document_type]: updater(
                prev[doc.document_type] ?? initialDraft(doc),
            ),
        }));
    };

    const selectTemplate = (doc: DocumentRow, template: TemplateOption) => {
        updateDraft(doc, (prev) => ({
            ...prev,
            template_key: template.key,
            paper_size: template.supported_paper_sizes.includes(prev.paper_size)
                ? prev.paper_size
                : template.paper_size,
            orientation: template.supported_orientations.includes(
                prev.orientation,
            )
                ? prev.orientation
                : template.orientation,
        }));
    };

    const toggleCopyEnabled = (doc: DocumentRow, copyKey: string) => {
        const draft = getDraft(doc);
        const target = draft.copies.find((c) => c.key === copyKey);
        if (!target) {
            return;
        }

        const enabledCount = draft.copies.filter((c) => c.enabled).length;
        if (target.enabled && enabledCount <= 1) {
            setLocalError('At least one applicable copy must be selected.');
            return;
        }

        updateDraft(doc, (prev) => ({
            ...prev,
            copies: prev.copies.map((c) =>
                c.key === copyKey ? { ...c, enabled: !c.enabled } : c,
            ),
        }));
    };

    const toggleCopyFreight = (doc: DocumentRow, copyKey: string) => {
        updateDraft(doc, (prev) => ({
            ...prev,
            copies: prev.copies.map((c) =>
                c.key === copyKey ? { ...c, show_freight: !c.show_freight } : c,
            ),
        }));
    };

    const submitSave = (doc: DocumentRow) => {
        const draft = getDraft(doc);
        if (doc.supports_copy_config) {
            const enabledCount = draft.copies.filter((c) => c.enabled).length;
            if (enabledCount < 1) {
                setLocalError('At least one applicable copy must be selected.');
                return;
            }
        }

        visit.submit(
            'post',
            links.store,
            {
                ...(company ? { company: company.id } : {}),
                ...(branch && doc.branch_overridable !== false
                    ? { branch_id: branch.id }
                    : {}),
                document_type: doc.document_type,
                template_key: draft.template_key,
                paper_size: draft.paper_size,
                orientation: draft.orientation,
                options: draft.options,
                ...(doc.supports_copy_config
                    ? {
                          copies: draft.copies.map((c) => ({
                              key: c.key,
                              enabled: c.enabled,
                              show_freight: c.show_freight,
                          })),
                      }
                    : {}),
            },
            {
                onSuccess: () => setConfirmDoc(null),
            },
        );
    };

    const handleSaveClick = (doc: DocumentRow) => {
        if (mode === 'all') {
            setConfirmDoc(doc);
            return;
        }
        submitSave(doc);
    };

    const submitSaveAll = () => {
        for (const doc of documents) {
            const draft = getDraft(doc);
            if (doc.supports_copy_config) {
                const enabledCount = draft.copies.filter(
                    (c) => c.enabled,
                ).length;
                if (enabledCount < 1) {
                    setLocalError(
                        `At least one applicable copy must be selected for ${doc.label}.`,
                    );
                    return;
                }
            }
        }

        visit.submit(
            'post',
            links.save_all,
            {
                ...(company ? { company: company.id } : {}),
                ...(branch ? { branch_id: branch.id } : {}),
                items: documents.map((doc) => {
                    const draft = getDraft(doc);
                    return {
                        document_type: doc.document_type,
                        template_key: draft.template_key,
                        paper_size: draft.paper_size,
                        orientation: draft.orientation,
                        options: draft.options,
                        ...(doc.supports_copy_config
                            ? {
                                  copies: draft.copies.map((c) => ({
                                      key: c.key,
                                      enabled: c.enabled,
                                      show_freight: c.show_freight,
                                  })),
                              }
                            : {}),
                    };
                }),
            },
            {
                onSuccess: () => setConfirmSaveAll(false),
            },
        );
    };

    const handleSaveAllClick = () => {
        if (mode === 'all') {
            setConfirmSaveAll(true);
            return;
        }
        submitSaveAll();
    };

    const openPreview = (doc: DocumentRow) => {
        const draft = getDraft(doc);
        const firstEnabled = draft.copies.find((c) => c.enabled);
        setPreviewDoc(doc);
        setPreviewCopyKey(firstEnabled?.key ?? '');
        setPreviewWithFreight(true);
    };

    const previewUrl = useMemo(() => {
        if (!previewDoc) {
            return '';
        }

        const draft = getDraft(previewDoc);
        const params = new URLSearchParams();
        if (company?.id) {
            params.set('company', company.id);
        }
        params.set('document_type', previewDoc.document_type);
        params.set('template_key', draft.template_key);
        params.set('paper_size', draft.paper_size);
        params.set('orientation', draft.orientation);
        params.set(
            'show_company_logo',
            draft.options?.show_company_logo !== false ? '1' : '0',
        );
        if (previewDoc.supports_freight_visibility) {
            params.set('with_freight', previewWithFreight ? '1' : '0');
            params.set(
                'show_logo_watermark',
                draft.options?.show_logo_watermark !== false ? '1' : '0',
            );
        }
        if (
            previewDoc.document_type === 'customer_invoice' ||
            previewDoc.document_type === 'trip_invoice'
        ) {
            params.set('invoice_terms_enabled', termsEnabled ? '1' : '0');
            params.set('invoice_terms', termsText);
            params.set('invoice_print_phone', termsPhone);
            params.set('invoice_print_email', termsEmail);
        }
        if (previewDoc.supports_copy_config) {
            if (previewCopyKey !== '') {
                params.set('copy_key', previewCopyKey);
            }
            params.set(
                'copies',
                JSON.stringify(
                    draft.copies.map((c) => ({
                        key: c.key,
                        enabled: c.enabled,
                        show_freight: c.show_freight,
                    })),
                ),
            );
        }

        return `${links.preview}?${params.toString()}#toolbar=0&navpanes=0&view=FitH`;
    }, [
        previewDoc,
        previewCopyKey,
        previewWithFreight,
        drafts,
        company?.id,
        termsEnabled,
        termsText,
        termsPhone,
        termsEmail,
    ]);

    const invoicePreviewDoc =
        documents.find((doc) => doc.document_type === 'customer_invoice') ??
        documents.find((doc) => doc.document_type === 'trip_invoice') ??
        null;

    const saveInvoiceTerms = () => {
        if (!company || !links.invoice_terms || !canManage) {
            return;
        }

        setSavingTerms(true);
        router.post(
            links.invoice_terms,
            {
                company: company.id,
                invoice_terms_enabled: termsEnabled,
                invoice_terms: termsText,
                invoice_print_phone: termsPhone,
                invoice_print_email: termsEmail,
            },
            {
                preserveScroll: true,
                onFinish: () => setSavingTerms(false),
            },
        );
    };

    const errorMessage =
        localError ??
        errors?.template_key ??
        errors?.document_type ??
        errors?.copies ??
        null;

    return (
        <>
            <Head
                title={
                    company
                        ? `Print configuration · ${company.name}`
                        : 'Print configuration · All companies'
                }
            />
            <OwnerPageHeader
                title="Print configuration"
                badges={
                    company ? (
                        <WorkspaceStatusBadge status={company.status} />
                    ) : null
                }
                actions={
                    <Button asChild variant="outline">
                        <Link href={links.companies}>Companies</Link>
                    </Button>
                }
            >
                {flash?.success ? (
                    <p
                        role="status"
                        className="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-200"
                    >
                        {flash.success}
                    </p>
                ) : null}

                {errorMessage ? (
                    <p
                        role="alert"
                        className="mb-4 rounded-xl border border-destructive/40 bg-destructive/10 px-4 py-3 text-sm text-destructive"
                    >
                        {errorMessage}
                    </p>
                ) : null}

                <div className="mb-6 flex flex-wrap items-start justify-between gap-4 rounded-xl border border-border bg-card p-4">
                    <div className="min-w-[260px] flex-1 space-y-2">
                        <Label htmlFor="company-scope">Company selection</Label>
                        <select
                            id="company-scope"
                            value={selectedCompanyId}
                            onChange={(event) =>
                                handleCompanyChange(event.target.value)
                            }
                            className="flex h-9 w-full max-w-md rounded-md border border-input bg-transparent px-3 text-sm"
                        >
                            <option value="">All companies</option>
                            {companyOptions.map((option) => (
                                <option key={option.id} value={option.id}>
                                    {option.name}
                                </option>
                            ))}
                        </select>
                        <p className="text-xs text-muted-foreground">
                            {mode === 'all'
                                ? 'Bulk mode: only common compatible templates are shown. Saving overwrites applicable companies.'
                                : branch
                                  ? `Branch override for ${branch.name}. Documents without an override inherit the company configuration, then the system default.`
                                  : 'Company configuration. Branch overrides, when set, take priority for that branch.'}
                        </p>
                    </div>
                    {company && mode === 'single' ? (
                        <div className="min-w-[220px] flex-1 space-y-2">
                            <Label htmlFor="branch-scope">Branch context</Label>
                            <select
                                id="branch-scope"
                                value={branch?.id ?? ''}
                                onChange={(event) =>
                                    handleBranchChange(event.target.value)
                                }
                                className="flex h-9 w-full max-w-md rounded-md border border-input bg-transparent px-3 text-sm"
                            >
                                <option value="">Company configuration</option>
                                {branchOptions.map((option) => (
                                    <option key={option.id} value={option.id}>
                                        {option.name}
                                    </option>
                                ))}
                            </select>
                            <p className="text-xs text-muted-foreground">
                                Choose a branch to view inherited settings or
                                save an override.
                            </p>
                        </div>
                    ) : null}
                    {canManage && documents.length > 0 ? (
                        <div className="flex flex-wrap items-center gap-2 pt-6">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={visit.processing}
                                onClick={() => setConfirmSetAllDefault(true)}
                            >
                                Set All to Default
                            </Button>
                            {hasAnyDirtyDoc ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    disabled={visit.processing}
                                    onClick={handleSaveAllClick}
                                >
                                    <Save className="mr-1.5 size-4" />
                                    Save All
                                </Button>
                            ) : null}
                        </div>
                    ) : null}
                </div>

                {company && invoiceTerms ? (
                    <section
                        id="invoice-terms"
                        className="mb-6 rounded-xl border border-border bg-card p-5"
                        data-testid="invoice-terms-config"
                    >
                        <h2 className="text-base font-semibold">
                            Invoice Terms & Conditions
                        </h2>
                        <p className="mt-1 text-sm text-muted-foreground">
                            These terms print on customer invoices for this
                            company. Issued invoices keep the terms captured
                            when they were created.
                        </p>
                        <div className="mt-4 flex items-center gap-2">
                            <Checkbox
                                id="invoice-terms-enabled"
                                checked={termsEnabled}
                                disabled={!canManage}
                                onCheckedChange={(checked) =>
                                    setTermsEnabled(checked === true)
                                }
                            />
                            <Label htmlFor="invoice-terms-enabled">
                                Print Terms & Conditions
                            </Label>
                        </div>
                        <div className="mt-4 space-y-1.5">
                            <Label htmlFor="invoice-terms-text">
                                Terms & Conditions
                            </Label>
                            <textarea
                                id="invoice-terms-text"
                                rows={6}
                                maxLength={4000}
                                disabled={!canManage}
                                className={textareaClass}
                                placeholder="Optional invoice terms. Line breaks and numbered terms are preserved."
                                value={termsText}
                                onChange={(event) =>
                                    setTermsText(event.target.value)
                                }
                            />
                            {errors?.invoice_terms ? (
                                <p className="text-sm text-destructive">
                                    {errors.invoice_terms}
                                </p>
                            ) : null}
                        </div>
                        <div className="mt-4 grid gap-4 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="invoice-print-phone">
                                    Phone Number (Optional)
                                </Label>
                                <input
                                    id="invoice-print-phone"
                                    type="tel"
                                    maxLength={20}
                                    disabled={!canManage}
                                    className="h-9 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                    placeholder="Invoice print phone"
                                    value={termsPhone}
                                    onChange={(event) =>
                                        setTermsPhone(event.target.value)
                                    }
                                />
                                {errors?.invoice_print_phone ? (
                                    <p className="text-sm text-destructive">
                                        {errors.invoice_print_phone}
                                    </p>
                                ) : null}
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="invoice-print-email">
                                    Email Address (Optional)
                                </Label>
                                <input
                                    id="invoice-print-email"
                                    type="email"
                                    maxLength={255}
                                    disabled={!canManage}
                                    className="h-9 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                    placeholder="Invoice print email"
                                    value={termsEmail}
                                    onChange={(event) =>
                                        setTermsEmail(event.target.value)
                                    }
                                />
                                {errors?.invoice_print_email ? (
                                    <p className="text-sm text-destructive">
                                        {errors.invoice_print_email}
                                    </p>
                                ) : null}
                            </div>
                        </div>
                        <div className="mt-4 flex flex-wrap gap-2">
                            {canManage ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    disabled={savingTerms}
                                    onClick={saveInvoiceTerms}
                                >
                                    <Save className="mr-1.5 size-4" />
                                    Save
                                </Button>
                            ) : null}
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={invoicePreviewDoc === null}
                                onClick={() => {
                                    if (invoicePreviewDoc) {
                                        openPreview(invoicePreviewDoc);
                                    }
                                }}
                            >
                                <Eye className="mr-1.5 size-4" />
                                Preview
                            </Button>
                        </div>
                    </section>
                ) : null}

                {documents.length === 0 ? (
                    <div className="rounded-xl border border-border bg-card p-8 text-center text-sm text-muted-foreground">
                        No printable transactional documents are available for
                        the current company selection.
                    </div>
                ) : (
                    <div className="grid gap-6">
                        {documents.map((doc) => {
                            const draft = getDraft(doc);
                            const activeTemplate =
                                doc.templates.find(
                                    (t) => t.key === draft.template_key,
                                ) ?? doc.templates[0];
                            const enabledCopies = draft.copies.filter(
                                (c) => c.enabled,
                            );

                            return (
                                <article
                                    key={doc.document_type}
                                    className="rounded-xl border border-border bg-card p-5"
                                    data-testid={`print-config-${doc.document_type}`}
                                >
                                    <header className="flex flex-wrap items-start justify-between gap-3 border-b border-border pb-4">
                                        <div>
                                            <div className="flex flex-wrap items-center gap-2">
                                                <h2 className="text-base font-semibold">
                                                    {doc.label}
                                                </h2>

                                                {doc.supports_copy_config ? (
                                                    <span className="rounded-md bg-muted px-2 py-0.5 text-xs font-medium text-muted-foreground">
                                                        {enabledCopies.length}{' '}
                                                        {enabledCopies.length ===
                                                        1
                                                            ? 'copy'
                                                            : 'copies'}
                                                    </span>
                                                ) : null}
                                                {mode === 'all' ? (
                                                    <>
                                                        <span className="rounded-md bg-blue-500/10 px-2 py-0.5 text-xs font-medium text-blue-700 dark:text-blue-300">
                                                            Applies to{' '}
                                                            {
                                                                doc.applicable_company_count
                                                            }{' '}
                                                            {doc.applicable_company_count ===
                                                            1
                                                                ? 'company'
                                                                : 'companies'}
                                                        </span>
                                                        {doc.is_mixed ? (
                                                            <span className="rounded-md bg-amber-500/10 px-2 py-0.5 text-xs font-medium text-amber-700 dark:text-amber-300">
                                                                Mixed across
                                                                companies
                                                            </span>
                                                        ) : null}
                                                    </>
                                                ) : (
                                                    <span className="text-xs text-muted-foreground">
                                                        {resolutionLabel(
                                                            doc.resolved
                                                                .resolution,
                                                            branch !== null,
                                                        )}
                                                    </span>
                                                )}
                                            </div>
                                            <p className="mt-1 text-xs text-muted-foreground">
                                                {doc.description}
                                            </p>
                                            {mode === 'all' &&
                                            doc.is_mixed &&
                                            doc.company_summaries ? (
                                                <p className="mt-1 text-xs text-amber-700 dark:text-amber-300">
                                                    Current:{' '}
                                                    {doc.company_summaries
                                                        .map(
                                                            (s) =>
                                                                `${s.company}: ${s.template_name} (${s.paper_size} ${s.orientation})`,
                                                        )
                                                        .join(' · ')}
                                                </p>
                                            ) : null}
                                        </div>
                                        <div className="flex items-center gap-2">
                                            {canManage &&
                                            links.reset &&
                                            mode === 'single' &&
                                            ((branch &&
                                                doc.resolved.resolution ===
                                                    'branch_override') ||
                                                (!branch &&
                                                    doc.resolved.resolution ===
                                                        'company_default')) ? (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    disabled={visit.processing}
                                                    onClick={() => {
                                                        if (!links.reset) {
                                                            return;
                                                        }

                                                        visit.submit(
                                                            'post',
                                                            links.reset,
                                                            {
                                                                ...(company
                                                                    ? {
                                                                          company:
                                                                              company.id,
                                                                      }
                                                                    : {}),
                                                                ...(branch
                                                                    ? {
                                                                          branch_id:
                                                                              branch.id,
                                                                      }
                                                                    : {}),
                                                                document_type:
                                                                    doc.document_type,
                                                            },
                                                        );
                                                    }}
                                                >
                                                    {branch
                                                        ? 'Reset to inherited'
                                                        : 'Reset to system'}
                                                </Button>
                                            ) : null}
                                            {canManage &&
                                            isDocDirty(doc) &&
                                            !(
                                                branch &&
                                                doc.branch_overridable === false
                                            ) ? (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    disabled={visit.processing}
                                                    onClick={() =>
                                                        handleSaveClick(doc)
                                                    }
                                                >
                                                    <Save className="mr-1.5 size-4" />
                                                    Save
                                                </Button>
                                            ) : null}
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                onClick={() => openPreview(doc)}
                                            >
                                                <Eye className="mr-1.5 size-4" />
                                                Preview
                                            </Button>
                                        </div>
                                    </header>

                                    <div className="mt-4 space-y-5">
                                        <div>
                                            <Label className="mb-2 block text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                                Print Template
                                            </Label>
                                            <div className="grid gap-3 md:grid-cols-3">
                                                {doc.templates.map(
                                                    (template) => {
                                                        const selected =
                                                            template.key ===
                                                            draft.template_key;
                                                        const isDefault =
                                                            template.key ===
                                                            doc.default_template;
                                                        return (
                                                            <button
                                                                key={
                                                                    template.key
                                                                }
                                                                type="button"
                                                                disabled={
                                                                    !canManage
                                                                }
                                                                onClick={() =>
                                                                    selectTemplate(
                                                                        doc,
                                                                        template,
                                                                    )
                                                                }
                                                                className={cn(
                                                                    'rounded-lg border p-3 text-left transition',
                                                                    selected
                                                                        ? 'border-primary bg-primary/5 ring-1 ring-primary'
                                                                        : 'border-border hover:border-primary/40',
                                                                )}
                                                            >
                                                                <div className="flex items-center justify-between gap-2">
                                                                    <span className="text-sm font-medium">
                                                                        {
                                                                            template.name
                                                                        }
                                                                    </span>
                                                                    <div className="flex items-center gap-1">
                                                                        {isDefault ? (
                                                                            <span className="rounded bg-muted px-1.5 py-0.5 text-[10px] font-medium text-muted-foreground">
                                                                                Default
                                                                            </span>
                                                                        ) : null}
                                                                        {selected ? (
                                                                            <span className="rounded bg-primary/15 px-1.5 py-0.5 text-[10px] font-medium text-primary">
                                                                                Selected
                                                                            </span>
                                                                        ) : null}
                                                                    </div>
                                                                </div>
                                                                <p className="mt-1 text-xs text-muted-foreground">
                                                                    {
                                                                        template.description
                                                                    }
                                                                </p>
                                                            </button>
                                                        );
                                                    },
                                                )}
                                            </div>
                                        </div>

                                        <div className="grid gap-4 md:grid-cols-3 md:items-end">
                                            <div className="space-y-1.5">
                                                <Label
                                                    htmlFor={`${doc.document_type}-paper`}
                                                >
                                                    Paper Size
                                                </Label>
                                                <select
                                                    id={`${doc.document_type}-paper`}
                                                    disabled={!canManage}
                                                    value={draft.paper_size}
                                                    onChange={(e) =>
                                                        updateDraft(
                                                            doc,
                                                            (prev) => ({
                                                                ...prev,
                                                                paper_size:
                                                                    e.target
                                                                        .value,
                                                            }),
                                                        )
                                                    }
                                                    className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                                                >
                                                    {(
                                                        activeTemplate?.supported_paper_sizes ?? [
                                                            'A4',
                                                        ]
                                                    ).map((size) => (
                                                        <option
                                                            key={size}
                                                            value={size}
                                                        >
                                                            {size}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>

                                            <div className="space-y-1.5">
                                                <Label
                                                    htmlFor={`${doc.document_type}-orientation`}
                                                >
                                                    Orientation
                                                </Label>
                                                <select
                                                    id={`${doc.document_type}-orientation`}
                                                    disabled={!canManage}
                                                    value={draft.orientation}
                                                    onChange={(e) =>
                                                        updateDraft(
                                                            doc,
                                                            (prev) => ({
                                                                ...prev,
                                                                orientation:
                                                                    e.target
                                                                        .value,
                                                            }),
                                                        )
                                                    }
                                                    className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm capitalize"
                                                >
                                                    {(
                                                        activeTemplate?.supported_orientations ?? [
                                                            'portrait',
                                                        ]
                                                    ).map((orient) => (
                                                        <option
                                                            key={orient}
                                                            value={orient}
                                                            className="capitalize"
                                                        >
                                                            {orient}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>

                                            <div className="flex h-9 items-center">
                                                <label className="flex cursor-pointer items-center gap-2 text-sm font-medium">
                                                    <input
                                                        type="checkbox"
                                                        checked={
                                                            draft.options
                                                                ?.show_company_logo ??
                                                            true
                                                        }
                                                        disabled={!canManage}
                                                        onChange={(e) =>
                                                            updateDraft(
                                                                doc,
                                                                (prev) => ({
                                                                    ...prev,
                                                                    options: {
                                                                        ...prev.options,
                                                                        show_company_logo:
                                                                            e
                                                                                .target
                                                                                .checked,
                                                                    },
                                                                }),
                                                            )
                                                        }
                                                        className="size-4 rounded border-input"
                                                    />
                                                    <span>
                                                        Show Company Logo
                                                    </span>
                                                </label>
                                            </div>
                                        </div>

                                        {doc.document_type ===
                                            'partload_bilty' &&
                                        draft.template_key ===
                                            'partload_bilingual' ? (
                                            <div className="mt-4 flex flex-wrap gap-6 rounded-lg border border-border/70 bg-muted/20 px-3 py-2.5 text-sm">
                                                <label className="flex items-center gap-2">
                                                    <input
                                                        type="checkbox"
                                                        checked={
                                                            draft.options
                                                                ?.show_invocation ??
                                                            true
                                                        }
                                                        disabled={!canManage}
                                                        onChange={(e) =>
                                                            updateDraft(
                                                                doc,
                                                                (prev) => ({
                                                                    ...prev,
                                                                    options: {
                                                                        ...prev.options,
                                                                        show_invocation:
                                                                            e
                                                                                .target
                                                                                .checked,
                                                                    },
                                                                }),
                                                            )
                                                        }
                                                        className="size-4 rounded border-input"
                                                    />
                                                    <span>
                                                        Show Invocation (।। श्री
                                                        गणेशाय नमः ।। &amp; ।। ॐ
                                                        श्री सतनाम साक्षी ।।)
                                                    </span>
                                                </label>
                                                <label className="flex items-center gap-2">
                                                    <input
                                                        type="checkbox"
                                                        checked={
                                                            draft.options
                                                                ?.show_logo_watermark ??
                                                            true
                                                        }
                                                        disabled={!canManage}
                                                        onChange={(e) =>
                                                            updateDraft(
                                                                doc,
                                                                (prev) => ({
                                                                    ...prev,
                                                                    options: {
                                                                        ...prev.options,
                                                                        show_logo_watermark:
                                                                            e
                                                                                .target
                                                                                .checked,
                                                                    },
                                                                }),
                                                            )
                                                        }
                                                        className="size-4 rounded border-input"
                                                    />
                                                    <span>
                                                        Show Logo as Watermark
                                                    </span>
                                                </label>
                                            </div>
                                        ) : null}

                                        {doc.supports_copy_config ? (
                                            <div>
                                                <div className="mb-2 flex items-center justify-between">
                                                    <Label className="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                                        Copy Types &amp; Freight
                                                        Visibility
                                                    </Label>
                                                    <span className="text-xs font-medium text-foreground">
                                                        Total Copies:{' '}
                                                        {enabledCopies.length}
                                                    </span>
                                                </div>
                                                <div className="divide-y divide-border rounded-lg border border-border">
                                                    {draft.copies.map(
                                                        (copy) => (
                                                            <div
                                                                key={copy.key}
                                                                className="flex flex-wrap items-center justify-between gap-3 px-3 py-2.5 text-sm"
                                                            >
                                                                <label className="flex items-center gap-2.5">
                                                                    <input
                                                                        type="checkbox"
                                                                        checked={
                                                                            copy.enabled
                                                                        }
                                                                        disabled={
                                                                            !canManage ||
                                                                            (copy.enabled &&
                                                                                enabledCopies.length <=
                                                                                    1)
                                                                        }
                                                                        onChange={() =>
                                                                            toggleCopyEnabled(
                                                                                doc,
                                                                                copy.key,
                                                                            )
                                                                        }
                                                                        className="size-4 rounded border-input"
                                                                    />
                                                                    <span className="font-medium">
                                                                        {
                                                                            copy.label
                                                                        }
                                                                    </span>
                                                                </label>

                                                                {doc.supports_freight_visibility ? (
                                                                    <div className="flex items-center gap-2">
                                                                        <span className="text-xs text-muted-foreground">
                                                                            Show
                                                                            Freight:
                                                                        </span>
                                                                        <div className="inline-flex rounded-md border border-border bg-muted/40 p-0.5 text-xs">
                                                                            <button
                                                                                type="button"
                                                                                disabled={
                                                                                    !canManage ||
                                                                                    !copy.enabled
                                                                                }
                                                                                onClick={() => {
                                                                                    if (
                                                                                        !copy.show_freight
                                                                                    ) {
                                                                                        toggleCopyFreight(
                                                                                            doc,
                                                                                            copy.key,
                                                                                        );
                                                                                    }
                                                                                }}
                                                                                className={cn(
                                                                                    'rounded px-2 py-0.5 font-medium transition',
                                                                                    copy.show_freight
                                                                                        ? 'bg-background text-foreground shadow-xs'
                                                                                        : 'text-muted-foreground',
                                                                                )}
                                                                            >
                                                                                Yes
                                                                            </button>
                                                                            <button
                                                                                type="button"
                                                                                disabled={
                                                                                    !canManage ||
                                                                                    !copy.enabled
                                                                                }
                                                                                onClick={() => {
                                                                                    if (
                                                                                        copy.show_freight
                                                                                    ) {
                                                                                        toggleCopyFreight(
                                                                                            doc,
                                                                                            copy.key,
                                                                                        );
                                                                                    }
                                                                                }}
                                                                                className={cn(
                                                                                    'rounded px-2 py-0.5 font-medium transition',
                                                                                    !copy.show_freight
                                                                                        ? 'bg-background text-foreground shadow-xs'
                                                                                        : 'text-muted-foreground',
                                                                                )}
                                                                            >
                                                                                No
                                                                            </button>
                                                                        </div>
                                                                    </div>
                                                                ) : null}
                                                            </div>
                                                        ),
                                                    )}
                                                </div>
                                            </div>
                                        ) : null}
                                    </div>
                                </article>
                            );
                        })}
                    </div>
                )}
            </OwnerPageHeader>

            <ConfirmationDialog
                open={confirmDoc !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setConfirmDoc(null);
                    }
                }}
                tone="status"
                title="Overwrite configuration for all applicable companies?"
                description="Saving in All Companies mode will completely overwrite this document's print configuration for every applicable active company. Companies where this document is not applicable will be skipped."
                confirmLabel="Overwrite all applicable"
                processing={visit.processing}
                onConfirm={() => {
                    if (confirmDoc) {
                        submitSave(confirmDoc);
                    }
                }}
            >
                {confirmDoc ? (
                    <ConfirmationInfoGrid
                        items={[
                            { label: 'Document', value: confirmDoc.label },
                            {
                                label: 'Companies affected',
                                value: `${confirmDoc.applicable_company_count} (${confirmDoc.applicable_company_names.join(', ')})`,
                            },
                            {
                                label: 'Template',
                                value:
                                    confirmDoc.templates.find(
                                        (t) =>
                                            t.key ===
                                            getDraft(confirmDoc).template_key,
                                    )?.name ??
                                    getDraft(confirmDoc).template_key,
                            },
                            {
                                label: 'Paper & Orientation',
                                value: `${getDraft(confirmDoc).paper_size} · ${getDraft(confirmDoc).orientation}`,
                            },
                        ]}
                    />
                ) : null}
            </ConfirmationDialog>

            <ConfirmationDialog
                open={confirmSaveAll}
                onOpenChange={setConfirmSaveAll}
                tone="status"
                title="Save all documents for all applicable companies?"
                description={`Saving all ${documents.length} document configurations in All Companies mode will completely overwrite each document's configuration across all applicable active companies.`}
                confirmLabel="Save All"
                processing={visit.processing}
                onConfirm={submitSaveAll}
            />

            <ConfirmationDialog
                open={confirmSetAllDefault}
                onOpenChange={setConfirmSetAllDefault}
                tone="status"
                title="Set all documents to System Default?"
                description={
                    company
                        ? `This will reset every document's print configuration (template, paper size, orientation, and Bilty copies) to System Default for ${company.name}.`
                        : "This will reset every document's print configuration (template, paper size, orientation, and Bilty copies) to System Default across all active companies."
                }
                confirmLabel="Set Default & Save"
                processing={visit.processing}
                onConfirm={() => {
                    visit.submit(
                        'post',
                        links.set_all_default,
                        company ? { company: company.id } : {},
                        {
                            onSuccess: () => setConfirmSetAllDefault(false),
                        },
                    );
                }}
            />

            <Dialog
                open={previewDoc !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setPreviewDoc(null);
                    }
                }}
            >
                <DialogContent
                    onEscapeKeyDown={() => setPreviewDoc(null)}
                    className="flex h-[100dvh] max-h-[100dvh] w-screen max-w-none flex-col rounded-none border-0 p-4 sm:max-w-none sm:p-6"
                >
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <FileText className="size-4" />
                            Template Preview · {previewDoc?.label}
                        </DialogTitle>
                        <DialogDescription>
                            Rendered using sample data with your current
                            (including unsaved) template, paper size,
                            orientation, copy, and freight settings.
                        </DialogDescription>
                    </DialogHeader>

                    {previewDoc ? (
                        <div className="flex min-h-0 flex-1 flex-col gap-3">
                            {(previewDoc.supports_copy_config ||
                                previewDoc.supports_freight_visibility) && (
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    {previewDoc.supports_copy_config ? (
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            {getDraft(previewDoc)
                                                .copies.filter((c) => c.enabled)
                                                .map((copy) => (
                                                    <Button
                                                        key={copy.key}
                                                        type="button"
                                                        size="sm"
                                                        variant={
                                                            previewCopyKey ===
                                                            copy.key
                                                                ? 'default'
                                                                : 'outline'
                                                        }
                                                        onClick={() =>
                                                            setPreviewCopyKey(
                                                                copy.key,
                                                            )
                                                        }
                                                    >
                                                        {copy.label}
                                                    </Button>
                                                ))}
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant={
                                                    previewCopyKey === ''
                                                        ? 'default'
                                                        : 'outline'
                                                }
                                                onClick={() =>
                                                    setPreviewCopyKey('')
                                                }
                                            >
                                                All copies
                                            </Button>
                                        </div>
                                    ) : null}

                                    {previewDoc.supports_freight_visibility ? (
                                        <div className="inline-flex rounded-md border border-border bg-muted/40 p-0.5 text-xs">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setPreviewWithFreight(false)
                                                }
                                                className={cn(
                                                    'rounded px-2.5 py-1 font-medium transition',
                                                    !previewWithFreight
                                                        ? 'bg-background text-foreground shadow-xs'
                                                        : 'text-muted-foreground',
                                                )}
                                            >
                                                Simulate Without Freight
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setPreviewWithFreight(true)
                                                }
                                                className={cn(
                                                    'rounded px-2.5 py-1 font-medium transition',
                                                    previewWithFreight
                                                        ? 'bg-background text-foreground shadow-xs'
                                                        : 'text-muted-foreground',
                                                )}
                                            >
                                                Simulate With Freight
                                            </button>
                                        </div>
                                    ) : null}
                                </div>
                            )}

                            <div className="min-h-0 flex-1 overflow-hidden rounded-lg border border-border bg-muted/20">
                                <iframe
                                    key={previewUrl}
                                    src={previewUrl}
                                    title="Print Configuration Sample Preview"
                                    className="h-full w-full"
                                />
                            </div>
                        </div>
                    ) : null}
                </DialogContent>
            </Dialog>
        </>
    );
}
