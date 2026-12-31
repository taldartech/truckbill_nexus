import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    Clock,
    Download,
    FilePlus2,
    History,
    Pencil,
    RefreshCw,
    RotateCcw,
    Settings2,
    Trash2,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import InputError from '@/components/input-error';
import {
    defaultSelectedFields,
    documentReviewFields,
    fetchTruckCreateSuggestion,
    isTelanganaVehicleNumber,
    isVahanVehicleNumber,
    reviewNeedsConfirmation,
    useVahanLookupAvailability,
    useVahanRequestGuard,
    VahanReviewPanel,
    type VahanSuggestion,
} from '@/components/ulip/vahan-lookup';
import { MasterAuditRemarkDialog } from '@/components/masters/master-audit-remark-dialog';
import { TablePagination } from '@/components/table-pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { formatDisplayDate } from '@/lib/dates';
import { useUlipFeature } from '@/lib/ulip-availability';
import { formatAmount } from '@/lib/display-format';
import { cn } from '@/lib/utils';

type DocumentAttachmentInfo = {
    id: string;
    original_name: string | null;
    is_downloadable: boolean;
    download_url: string | null;
};

type VehicleDocumentRow = {
    id: string;
    vehicle_id: string;
    vehicle_registration_number: string | null;
    vehicle_url: string | null;
    vehicle_document_type_id: string;
    document_type_name: string;
    document_type_code: string | null;
    is_expiry_applicable: boolean;
    document_number: string | null;
    issuing_authority: string | null;
    issue_date: string | null;
    effective_date: string | null;
    expiry_date: string | null;
    days_until_expiry: number | null;
    status:
        | 'valid'
        | 'expiring_soon'
        | 'expired'
        | 'renewal_pending'
        | 'superseded';
    status_label: string;
    status_tone: string;
    version: number;
    is_current: boolean;
    is_renewal_pending: boolean;
    superseded_at: string | null;
    document_amount: string | null;
    vendor_party_id: string | null;
    vendor_name: string | null;
    payment_status: string | null;
    payment_mode: string | null;
    bank_cash_account_id: string | null;
    reminder_days: number[];
    reminder_days_override: number[] | null;
    remarks: string | null;
    attachment: DocumentAttachmentInfo | null;
    links: {
        renew: string;
        renewalPending: string;
        update: string;
        destroy: string;
        history: string;
    };
};

type VehicleDocumentTypeItem = {
    id: string;
    code: string;
    name: string;
    is_expiry_applicable: boolean;
    is_expiry_required: boolean;
    is_number_required: boolean;
    is_attachment_required: boolean;
    reminder_days: number[];
    compliance_policy: 'ignore' | 'warn' | 'block';
    compliance_policy_label: string;
    is_system_default: boolean;
    is_active: boolean;
    links: { update: string; destroy: string };
};

type VehicleOption = {
    id: string;
    registration_number: string;
    label: string;
};

type PartyOption = { id: string; name: string };
type BankOption = { id: string; name: string; account_type: string };
type SelectOption = { value: string; label: string };

type ReminderPreviewItem = {
    lead_days: number;
    scheduled_date: string;
    already_sent: boolean;
};

type Props = {
    company: { id: string; name: string; status: string };
    branch: { id: string; name: string; status: string };
    today: string;
    permissions: { can_manage: boolean; can_view_amounts: boolean };
    filters: {
        q: string;
        vehicle_id: string;
        vehicle_document_type_id: string;
        status: string;
        expiry_from: string;
        expiry_to: string;
        include_superseded: boolean;
    };
    summary: {
        total: number;
        valid: number;
        expiring_soon: number;
        expired: number;
        renewal_pending: number;
        total_amount: string | null;
    };
    documents: {
        data: VehicleDocumentRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        };
    };
    documentTypes: VehicleDocumentTypeItem[];
    statusOptions: SelectOption[];
    compliancePolicies: SelectOption[];
    vehicles: VehicleOption[];
    vendors: PartyOption[];
    bankAccounts: BankOption[];
    paymentModes: SelectOption[];
    links: { index: string; store: string; typesStore: string };
};

const statusToneClass: Record<VehicleDocumentRow['status'], string> = {
    valid: 'border-[#2FB36F]/30 bg-[#2FB36F]/10 text-[#1f6b45]',
    expiring_soon: 'border-[#FFC107]/40 bg-[#FFC107]/15 text-[#8a6a00]',
    renewal_pending: 'border-amber-500/40 bg-amber-50 text-amber-800',
    expired: 'border-destructive/30 bg-destructive/10 text-destructive',
    superseded: 'border-slate-300 bg-slate-100 text-slate-600',
};

function expiryCountdownLabel(row: VehicleDocumentRow): string {
    if (!row.is_expiry_applicable || !row.expiry_date) {
        return 'No expiry';
    }
    if (row.days_until_expiry === null) {
        return formatDisplayDate(row.expiry_date);
    }
    if (row.days_until_expiry < 0) {
        return `${Math.abs(row.days_until_expiry)}d overdue`;
    }
    if (row.days_until_expiry === 0) {
        return 'Expires today';
    }
    return `${row.days_until_expiry}d left`;
}

const ATTACHMENT_HINT =
    'PDF / image files. Max file size: 2 MB.';

/**
 * Payment fields the server requires, depending on payment status and amount.
 */
function requiredPaymentFields(data: {
    payment_status: string;
    document_amount: string;
}): { amount: boolean; vendor: boolean } {
    return {
        amount: data.payment_status === 'paid',
        vendor:
            data.payment_status === 'unpaid' &&
            Number(data.document_amount) > 0,
    };
}

export default function VehicleDocumentsIndex({
    branch,
    today,
    permissions,
    filters,
    summary,
    documents,
    documentTypes,
    statusOptions,
    compliancePolicies,
    vehicles,
    vendors,
    bankAccounts,
    paymentModes,
    links,
}: Props) {
    const { flash } = usePage<{ flash?: { success?: string | null } }>().props;
    const [registerOpen, setRegisterOpen] = useState(false);
    const vahanLookupAvailable = useVahanLookupAvailability();
    const tgvahanLookupAvailable = useUlipFeature('tgvahan_lookup');
    const vehicleLookupAvailable =
        vahanLookupAvailable || tgvahanLookupAvailable;
    const [fetchFromVahan, setFetchFromVahan] = useState(false);
    const [vahanLoading, setVahanLoading] = useState(false);
    const [vahanMessage, setVahanMessage] = useState<string | null>(null);
    const [vahanSuggestion, setVahanSuggestion] =
        useState<VahanSuggestion | null>(null);
    const [vahanReviewOpen, setVahanReviewOpen] = useState(false);
    const [vahanSelected, setVahanSelected] = useState<Record<string, boolean>>(
        {},
    );
    const vahanRequestId = useVahanRequestGuard();
    const lastAppliedVahanTypeId = useRef('');
    const [renewTarget, setRenewTarget] = useState<VehicleDocumentRow | null>(
        null,
    );
    const [editTarget, setEditTarget] = useState<VehicleDocumentRow | null>(
        null,
    );
    const [deleteTarget, setDeleteTarget] = useState<VehicleDocumentRow | null>(
        null,
    );
    const [pendingToggleTarget, setPendingToggleTarget] =
        useState<VehicleDocumentRow | null>(null);
    const [typesModalOpen, setTypesModalOpen] = useState(false);
    const [historyModal, setHistoryModal] = useState<{
        doc: VehicleDocumentRow;
        versions: VehicleDocumentRow[];
        schedule: ReminderPreviewItem[];
        loading: boolean;
    } | null>(null);

    const activeTypes = useMemo(
        () => documentTypes.filter((t) => t.is_active),
        [documentTypes],
    );

    const registerForm = useForm<{
        vehicle_id: string;
        vehicle_document_type_id: string;
        document_number: string;
        issuing_authority: string;
        issue_date: string;
        effective_date: string;
        expiry_date: string;
        document_amount: string;
        vendor_party_id: string;
        payment_status: string;
        payment_mode: string;
        bank_cash_account_id: string;
        reminder_days_override: string;
        remarks: string;
        file: File | null;
    }>({
        vehicle_id: filters.vehicle_id || '',
        vehicle_document_type_id: activeTypes[0]?.id ?? '',
        document_number: '',
        issuing_authority: '',
        issue_date: today,
        effective_date: today,
        expiry_date: '',
        document_amount: '',
        vendor_party_id: '',
        payment_status: 'na',
        payment_mode: paymentModes[0]?.value ?? 'bank_transfer',
        bank_cash_account_id: '',
        reminder_days_override: '',
        remarks: '',
        file: null,
    });

    const selectedRegType = useMemo(
        () =>
            documentTypes.find(
                (t) => t.id === registerForm.data.vehicle_document_type_id,
            ) ?? null,
        [documentTypes, registerForm.data.vehicle_document_type_id],
    );

    const selectedRegisterVehicle = useMemo(
        () =>
            vehicles.find(
                (vehicle) => vehicle.id === registerForm.data.vehicle_id,
            ) ?? null,
        [registerForm.data.vehicle_id, vehicles],
    );

    const vahanDocumentFields = useMemo(
        () =>
            vahanSuggestion
                ? documentReviewFields(
                      vahanSuggestion,
                      selectedRegType?.code ?? null,
                      {
                          vehicleNumber:
                              selectedRegisterVehicle?.registration_number ??
                              '',
                          documentNumber: registerForm.data.document_number,
                          issuingAuthority: registerForm.data.issuing_authority,
                          issueDate:
                              registerForm.data.issue_date === today
                                  ? ''
                                  : registerForm.data.issue_date,
                          effectiveDate:
                              registerForm.data.effective_date === today
                                  ? ''
                                  : registerForm.data.effective_date,
                          expiryDate: registerForm.data.expiry_date,
                          expiryApplicable:
                              selectedRegType?.is_expiry_applicable !== false,
                      },
                  )
                : [],
        [
            registerForm.data.document_number,
            registerForm.data.effective_date,
            registerForm.data.expiry_date,
            registerForm.data.issue_date,
            registerForm.data.issuing_authority,
            selectedRegType?.code,
            selectedRegType?.is_expiry_applicable,
            selectedRegisterVehicle?.registration_number,
            vahanSuggestion,
        ],
    );

    const registerFormDataRef = useRef(registerForm.data);
    registerFormDataRef.current = registerForm.data;
    const registerVahanLookupRef = useRef({
        typeId: registerForm.data.vehicle_document_type_id,
        typeCode: selectedRegType?.code ?? null,
        expiryApplicable: selectedRegType?.is_expiry_applicable !== false,
        vehicleNumber: selectedRegisterVehicle?.registration_number ?? '',
    });
    registerVahanLookupRef.current = {
        typeId: registerForm.data.vehicle_document_type_id,
        typeCode: selectedRegType?.code ?? null,
        expiryApplicable: selectedRegType?.is_expiry_applicable !== false,
        vehicleNumber: selectedRegisterVehicle?.registration_number ?? '',
    };

    const renewForm = useForm<{
        document_number: string;
        issuing_authority: string;
        issue_date: string;
        effective_date: string;
        expiry_date: string;
        document_amount: string;
        vendor_party_id: string;
        payment_status: string;
        payment_mode: string;
        bank_cash_account_id: string;
        reminder_days_override: string;
        remarks: string;
        file: File | null;
    }>({
        document_number: '',
        issuing_authority: '',
        issue_date: today,
        effective_date: today,
        expiry_date: '',
        document_amount: '',
        vendor_party_id: '',
        payment_status: 'na',
        payment_mode: paymentModes[0]?.value ?? 'bank_transfer',
        bank_cash_account_id: '',
        reminder_days_override: '',
        remarks: '',
        file: null,
    });

    const editForm = useForm<{
        document_number: string;
        issuing_authority: string;
        issue_date: string;
        effective_date: string;
        expiry_date: string;
        document_amount: string;
        vendor_party_id: string;
        payment_status: string;
        payment_mode: string;
        bank_cash_account_id: string;
        reminder_days_override: string;
        remarks: string;
        remark: string;
        file: File | null;
    }>({
        document_number: '',
        issuing_authority: '',
        issue_date: '',
        effective_date: '',
        expiry_date: '',
        document_amount: '',
        vendor_party_id: '',
        payment_status: 'na',
        payment_mode: paymentModes[0]?.value ?? 'bank_transfer',
        bank_cash_account_id: '',
        reminder_days_override: '',
        remarks: '',
        remark: '',
        file: null,
    });

    const typeCreateForm = useForm<{
        name: string;
        is_expiry_applicable: boolean;
        is_expiry_required: boolean;
        is_number_required: boolean;
        is_attachment_required: boolean;
        reminder_days: string;
        compliance_policy: 'ignore' | 'warn' | 'block';
    }>({
        name: '',
        is_expiry_applicable: true,
        is_expiry_required: true,
        is_number_required: false,
        is_attachment_required: false,
        reminder_days: '30, 15, 7, 1, 0',
        compliance_policy: 'warn',
    });

    const openRenew = (doc: VehicleDocumentRow) => {
        renewForm.reset();
        renewForm.clearErrors();
        renewForm.setData({
            document_number: doc.document_number ?? '',
            issuing_authority: doc.issuing_authority ?? '',
            issue_date: today,
            effective_date: today,
            expiry_date: '',
            document_amount: doc.document_amount ?? '',
            vendor_party_id: doc.vendor_party_id ?? '',
            payment_status: doc.payment_status ?? 'na',
            payment_mode:
                doc.payment_mode ?? paymentModes[0]?.value ?? 'bank_transfer',
            bank_cash_account_id: doc.bank_cash_account_id ?? '',
            reminder_days_override: doc.reminder_days_override
                ? doc.reminder_days_override.join(', ')
                : '',
            remarks: `Renewal of ${doc.document_type_name} v${doc.version}`,
            file: null,
        });
        setRenewTarget(doc);
    };

    const openEdit = (doc: VehicleDocumentRow) => {
        editForm.reset();
        editForm.clearErrors();
        editForm.setData({
            document_number: doc.document_number ?? '',
            issuing_authority: doc.issuing_authority ?? '',
            issue_date: doc.issue_date ?? '',
            effective_date: doc.effective_date ?? '',
            expiry_date: doc.expiry_date ?? '',
            document_amount: doc.document_amount ?? '',
            vendor_party_id: doc.vendor_party_id ?? '',
            payment_status: doc.payment_status ?? 'na',
            payment_mode:
                doc.payment_mode ?? paymentModes[0]?.value ?? 'bank_transfer',
            bank_cash_account_id: doc.bank_cash_account_id ?? '',
            reminder_days_override: doc.reminder_days_override
                ? doc.reminder_days_override.join(', ')
                : '',
            remarks: doc.remarks ?? '',
            remark: '',
            file: null,
        });
        setEditTarget(doc);
    };

    const openHistory = async (doc: VehicleDocumentRow) => {
        setHistoryModal({ doc, versions: [], schedule: [], loading: true });
        try {
            const res = await fetch(doc.links.history, {
                headers: { Accept: 'application/json' },
            });
            const data = (await res.json()) as {
                versions: VehicleDocumentRow[];
                reminder_schedule: ReminderPreviewItem[];
            };
            setHistoryModal({
                doc,
                versions: data.versions ?? [],
                schedule: data.reminder_schedule ?? [],
                loading: false,
            });
        } catch {
            setHistoryModal({
                doc,
                versions: [],
                schedule: [],
                loading: false,
            });
        }
    };

    const resetVahanRegisterState = () => {
        vahanRequestId.current += 1;
        lastAppliedVahanTypeId.current = '';
        setFetchFromVahan(false);
        setVahanLoading(false);
        setVahanMessage(null);
        setVahanSuggestion(null);
        setVahanReviewOpen(false);
        setVahanSelected({});
    };

    const registerVahanCurrentValues = (replaceUnmapped: boolean) => {
        const current = registerFormDataRef.current;

        return {
            vehicleNumber: registerVahanLookupRef.current.vehicleNumber,
            documentNumber: replaceUnmapped ? '' : current.document_number,
            issuingAuthority: replaceUnmapped ? '' : current.issuing_authority,
            issueDate:
                replaceUnmapped || current.issue_date === today
                    ? ''
                    : current.issue_date,
            effectiveDate:
                replaceUnmapped || current.effective_date === today
                    ? ''
                    : current.effective_date,
            expiryDate: replaceUnmapped ? '' : current.expiry_date,
            expiryApplicable: registerVahanLookupRef.current.expiryApplicable,
        };
    };

    const applyVahanDocumentFields = (
        fields: ReturnType<typeof documentReviewFields>,
        selected: Record<string, boolean>,
        replaceUnmapped = false,
    ) => {
        const current = registerFormDataRef.current;
        const next = {
            document_number: replaceUnmapped ? '' : current.document_number,
            issuing_authority: replaceUnmapped ? '' : current.issuing_authority,
            issue_date: replaceUnmapped ? today : current.issue_date,
            effective_date: replaceUnmapped ? today : current.effective_date,
            expiry_date: replaceUnmapped ? '' : current.expiry_date,
        };

        fields.forEach((field) => {
            if (!selected[field.key] || field.key === 'vehicle_number') {
                return;
            }
            if (
                field.key === 'document_number' ||
                field.key === 'issuing_authority' ||
                field.key === 'issue_date' ||
                field.key === 'effective_date' ||
                field.key === 'expiry_date'
            ) {
                next[field.key] = field.next;
            }
        });

        registerForm.setData({
            ...registerFormDataRef.current,
            ...next,
        });
        lastAppliedVahanTypeId.current = registerVahanLookupRef.current.typeId;
        setVahanReviewOpen(false);
        setVahanSelected({});
        setVahanMessage(
            fields.some(
                (field) =>
                    field.key !== 'vehicle_number' && selected[field.key],
            )
                ? null
                : 'VAHAN does not provide extra details for this document type. Enter them manually.',
        );
    };

    const applyFetchedVahanSuggestion = (
        suggestion: VahanSuggestion,
        replaceUnmapped: boolean,
        reviewIfNeeded: boolean,
    ) => {
        const fields = documentReviewFields(
            suggestion,
            registerVahanLookupRef.current.typeCode,
            registerVahanCurrentValues(replaceUnmapped),
        );
        const selected = defaultSelectedFields(fields);
        if (reviewIfNeeded && reviewNeedsConfirmation(fields)) {
            setVahanSuggestion(suggestion);
            setVahanSelected(selected);
            setVahanReviewOpen(true);
            return;
        }

        setVahanSuggestion(suggestion);
        applyVahanDocumentFields(fields, selected, replaceUnmapped);
    };

    const fetchVahanForRegister = async () => {
        const vehicle = selectedRegisterVehicle;
        if (!vehicle) {
            setVahanMessage(
                'Select an Own Vehicle before fetching from VAHAN.',
            );
            return;
        }
        if (!isVahanVehicleNumber(vehicle.registration_number)) {
            setVahanMessage(
                'This vehicle number cannot be looked up in VAHAN. Enter the document details manually.',
            );
            return;
        }
        if (
            isTelanganaVehicleNumber(vehicle.registration_number) &&
            !tgvahanLookupAvailable
        ) {
            setVahanMessage(
                'Telangana VAHAN lookup is not available for this account.',
            );
            return;
        }
        if (
            !isTelanganaVehicleNumber(vehicle.registration_number) &&
            !vahanLookupAvailable
        ) {
            setVahanMessage('VAHAN lookup is not available for this account.');
            return;
        }

        const id = ++vahanRequestId.current;
        lastAppliedVahanTypeId.current = '';
        setVahanLoading(true);
        setVahanMessage(null);
        setVahanSuggestion(null);
        setVahanReviewOpen(false);

        try {
            const result = await fetchTruckCreateSuggestion({
                vehicleNumber: vehicle.registration_number,
                vehicleId: vehicle.id,
            });
            if (id !== vahanRequestId.current) {
                return;
            }
            if (result.status !== 'success' || !result.suggestion) {
                setVahanMessage(
                    result.message || 'VAHAN lookup could not be completed.',
                );
                return;
            }

            applyFetchedVahanSuggestion(result.suggestion, false, true);
        } catch {
            if (id === vahanRequestId.current) {
                setVahanMessage('VAHAN lookup could not be completed.');
            }
        } finally {
            if (id === vahanRequestId.current) {
                setVahanLoading(false);
            }
        }
    };

    useEffect(() => {
        if (!registerOpen || !fetchFromVahan) {
            return;
        }
        void fetchVahanForRegister();
        // Fetch when the checkbox is on and the selected vehicle changes.
        // Document type remaps from the already fetched suggestion below.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [fetchFromVahan, registerForm.data.vehicle_id, registerOpen]);

    useEffect(() => {
        if (
            !registerOpen ||
            !fetchFromVahan ||
            vahanLoading ||
            !vahanSuggestion ||
            vahanReviewOpen
        ) {
            return;
        }

        const typeId = registerForm.data.vehicle_document_type_id;
        if (typeId === '' || typeId === lastAppliedVahanTypeId.current) {
            return;
        }

        lastAppliedVahanTypeId.current = typeId;
        applyFetchedVahanSuggestion(vahanSuggestion, true, false);
        // Reapply mapped VAHAN dates when Document Type changes after fetch.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [
        fetchFromVahan,
        registerForm.data.vehicle_document_type_id,
        registerOpen,
        vahanLoading,
        vahanReviewOpen,
        vahanSuggestion,
    ]);

    useEffect(() => {
        if (!fetchFromVahan || !vahanSuggestion || !vahanReviewOpen) {
            return;
        }
        setVahanSelected(defaultSelectedFields(vahanDocumentFields));
    }, [fetchFromVahan, vahanDocumentFields, vahanReviewOpen, vahanSuggestion]);

    const submitRegister = (event: FormEvent) => {
        event.preventDefault();
        registerForm.post(links.store, {
            forceFormData: true,
            onSuccess: () => {
                setRegisterOpen(false);
                registerForm.reset();
                resetVahanRegisterState();
            },
        });
    };

    const submitRenew = (event: FormEvent) => {
        event.preventDefault();
        if (!renewTarget) {
            return;
        }
        renewForm.post(renewTarget.links.renew, {
            forceFormData: true,
            onSuccess: () => {
                setRenewTarget(null);
                renewForm.reset();
            },
        });
    };

    const submitEdit = (event: FormEvent) => {
        event.preventDefault();
        if (!editTarget) {
            return;
        }
        editForm.transform((data) => ({ ...data, _method: 'patch' }));
        editForm.post(editTarget.links.update, {
            forceFormData: true,
            onSuccess: () => {
                setEditTarget(null);
                editForm.reset();
            },
        });
    };

    const submitCreateType = (event: FormEvent) => {
        event.preventDefault();
        typeCreateForm.post(links.typesStore, {
            onSuccess: () => typeCreateForm.reset(),
        });
    };

    const renewDocType = useMemo(
        () =>
            renewTarget
                ? (documentTypes.find(
                      (t) => t.id === renewTarget.vehicle_document_type_id,
                  ) ?? null)
                : null,
        [documentTypes, renewTarget],
    );

    const editDocType = useMemo(
        () =>
            editTarget
                ? (documentTypes.find(
                      (t) => t.id === editTarget.vehicle_document_type_id,
                  ) ?? null)
                : null,
        [documentTypes, editTarget],
    );

    const registerPaymentRequired = requiredPaymentFields(registerForm.data);
    const renewPaymentRequired = requiredPaymentFields(renewForm.data);
    const isEditFileRequired =
        editDocType?.is_attachment_required === true &&
        editTarget?.attachment === null;

    return (
        <>
            <Head title={`Vehicle Documents · ${branch.name}`} />
            <AppIndexPage>
                <div className="mb-3 grid grid-cols-2 gap-2.5 sm:grid-cols-3 lg:grid-cols-6">
                    <div className="rounded-lg border border-border bg-card px-3 py-2">
                        <p className="text-[11px] font-medium text-muted-foreground">
                            Active Documents
                        </p>
                        <p className="mt-0.5 text-lg font-semibold">
                            {summary.total}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card px-3 py-2">
                        <p className="flex items-center gap-1 text-[11px] font-medium text-[#1f6b45]">
                            <CheckCircle2 className="size-3" /> Valid
                        </p>
                        <p className="mt-0.5 text-lg font-semibold">
                            {summary.valid}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card px-3 py-2">
                        <p className="flex items-center gap-1 text-[11px] font-medium text-[#8a6a00]">
                            <Clock className="size-3" /> Expiring Soon
                        </p>
                        <p className="mt-0.5 text-lg font-semibold">
                            {summary.expiring_soon}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card px-3 py-2">
                        <p className="flex items-center gap-1 text-[11px] font-medium text-destructive">
                            <AlertTriangle className="size-3" /> Expired
                        </p>
                        <p className="mt-0.5 text-lg font-semibold">
                            {summary.expired}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card px-3 py-2">
                        <p className="text-[11px] font-medium text-amber-700">
                            Renewal Pending
                        </p>
                        <p className="mt-0.5 text-lg font-semibold">
                            {summary.renewal_pending}
                        </p>
                    </div>
                    {permissions.can_view_amounts &&
                    summary.total_amount !== null ? (
                        <div className="rounded-lg border border-border bg-card px-3 py-2">
                            <p className="text-[11px] font-medium text-muted-foreground">
                                Current Doc Fees
                            </p>
                            <p className="mt-0.5 text-lg font-semibold tabular-nums">
                                {formatAmount(summary.total_amount)}
                            </p>
                        </div>
                    ) : null}
                </div>

                <AppIndexListCard
                    title="Vehicle Documents"
                    toolbar={
                        <div className="flex flex-wrap items-center gap-2">
                            {permissions.can_manage ? (
                                <>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        onClick={() => setTypesModalOpen(true)}
                                    >
                                        <Settings2 className="size-3.5" />
                                        Document Types & Policies
                                    </Button>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="primary"
                                        onClick={() => {
                                            registerForm.clearErrors();
                                            setRegisterOpen(true);
                                        }}
                                    >
                                        <FilePlus2 className="size-3.5" />
                                        Register Document
                                    </Button>
                                </>
                            ) : null}
                        </div>
                    }
                >
                    {flash?.success ? (
                        <p
                            role="status"
                            className="border-b border-[#e5e7eb] bg-[#f8fafc] px-4 py-2 text-sm text-[#334155]"
                        >
                            {flash.success}
                        </p>
                    ) : null}

                    <AppIndexFilters
                        onSubmit={(event) => {
                            event.preventDefault();
                            const form = event.currentTarget;
                            const val = (name: string) =>
                                (
                                    form.elements.namedItem(
                                        name,
                                    ) as HTMLInputElement | null
                                )?.value.trim() || undefined;
                            const includeSuperseded = (
                                form.elements.namedItem(
                                    'include_superseded',
                                ) as HTMLInputElement | null
                            )?.checked;

                            router.get(
                                links.index,
                                {
                                    q: val('q'),
                                    vehicle_id: val('vehicle_id'),
                                    vehicle_document_type_id: val(
                                        'vehicle_document_type_id',
                                    ),
                                    status: val('status'),
                                    expiry_from: val('expiry_from'),
                                    expiry_to: val('expiry_to'),
                                    include_superseded: includeSuperseded
                                        ? 1
                                        : undefined,
                                },
                                { preserveState: true, replace: true },
                            );
                        }}
                    >
                        <div className="w-full space-y-1 sm:w-44">
                            <Label htmlFor="q">Search</Label>
                            <Input
                                id="q"
                                name="q"
                                defaultValue={filters.q}
                                placeholder="Reg no, doc no…"
                            />
                        </div>
                        <div className="w-full space-y-1 sm:w-44">
                            <Label htmlFor="filter-vehicle">Vehicle</Label>
                            <select
                                id="filter-vehicle"
                                name="vehicle_id"
                                defaultValue={filters.vehicle_id}
                                className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                            >
                                <option value="">All Own Vehicles</option>
                                {vehicles.map((v) => (
                                    <option key={v.id} value={v.id}>
                                        {v.registration_number}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="w-full space-y-1 sm:w-44">
                            <Label htmlFor="filter-type">Document Type</Label>
                            <select
                                id="filter-type"
                                name="vehicle_document_type_id"
                                defaultValue={filters.vehicle_document_type_id}
                                className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                            >
                                <option value="">All Types</option>
                                {documentTypes.map((t) => (
                                    <option key={t.id} value={t.id}>
                                        {t.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="w-full space-y-1 sm:w-36">
                            <Label htmlFor="filter-status">Status</Label>
                            <select
                                id="filter-status"
                                name="status"
                                defaultValue={filters.status}
                                className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                            >
                                <option value="">All Current</option>
                                {statusOptions.map((s) => (
                                    <option key={s.value} value={s.value}>
                                        {s.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="w-full max-w-full min-w-0 flex-[1_1_12rem] space-y-1 sm:max-w-[14rem]">
                            <Label htmlFor="expiry_from">Expiry From</Label>
                            <Input
                                id="expiry_from"
                                name="expiry_from"
                                type="date"
                                defaultValue={filters.expiry_from}
                            />
                        </div>
                        <div className="w-full max-w-full min-w-0 flex-[1_1_12rem] space-y-1 sm:max-w-[14rem]">
                            <Label htmlFor="expiry_to">Expiry To</Label>
                            <Input
                                id="expiry_to"
                                name="expiry_to"
                                type="date"
                                defaultValue={filters.expiry_to}
                            />
                        </div>
                        <label className="flex items-center gap-1.5 pb-1.5 text-xs text-muted-foreground">
                            <input
                                type="checkbox"
                                name="include_superseded"
                                defaultChecked={filters.include_superseded}
                            />
                            Include superseded
                        </label>
                        <div className="flex shrink-0 items-center gap-2">
                            <Button
                                type="submit"
                                size="sm"
                                variant="primary"
                                className="h-9"
                            >
                                Apply
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                className="h-9"
                                onClick={() =>
                                    router.get(
                                        links.index,
                                        {},
                                        { replace: true },
                                    )
                                }
                            >
                                <RotateCcw className="size-3.5" />
                                Reset
                            </Button>
                        </div>
                    </AppIndexFilters>

                    <div className="overflow-x-auto">
                        <table className="w-full border-collapse text-left text-sm">
                            <thead className="border-y border-border bg-muted/40 text-xs text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2 font-medium">
                                        Vehicle
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Document Type
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Doc No / Authority
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Issue / Expiry
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Status
                                    </th>
                                    {permissions.can_view_amounts ? (
                                        <th className="px-3 py-2 font-medium">
                                            Cost & Vendor
                                        </th>
                                    ) : null}
                                    <th className="px-3 py-2 font-medium">
                                        File
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border">
                                {documents.data.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={
                                                permissions.can_view_amounts
                                                    ? 8
                                                    : 7
                                            }
                                            className="px-4 py-8 text-center text-sm text-muted-foreground"
                                        >
                                            No vehicle documents match the
                                            current filters.
                                        </td>
                                    </tr>
                                ) : (
                                    documents.data.map((row) => (
                                        <tr
                                            key={row.id}
                                            className="hover:bg-muted/20"
                                        >
                                            <td className="px-3 py-2 font-medium">
                                                {row.vehicle_url ? (
                                                    <Link
                                                        href={row.vehicle_url}
                                                        className="text-primary hover:underline"
                                                    >
                                                        {row.vehicle_registration_number ??
                                                            '—'}
                                                    </Link>
                                                ) : (
                                                    (row.vehicle_registration_number ??
                                                    '—')
                                                )}
                                            </td>
                                            <td className="px-3 py-2">
                                                <div className="font-medium">
                                                    {row.document_type_name}
                                                </div>
                                                <div className="text-xs text-muted-foreground">
                                                    v{row.version} · Reminders:{' '}
                                                    {row.reminder_days
                                                        .map((d) =>
                                                            d === 0
                                                                ? 'Due day'
                                                                : `${d}d`,
                                                        )
                                                        .join(', ')}
                                                </div>
                                            </td>
                                            <td className="px-3 py-2">
                                                <div>
                                                    {row.document_number ?? '—'}
                                                </div>
                                                <div className="text-xs text-muted-foreground">
                                                    {row.issuing_authority ??
                                                        '—'}
                                                </div>
                                            </td>
                                            <td className="px-3 py-2">
                                                <div className="text-xs text-muted-foreground">
                                                    Issued:{' '}
                                                    {row.issue_date
                                                        ? formatDisplayDate(
                                                              row.issue_date,
                                                          )
                                                        : '—'}
                                                </div>
                                                <div>
                                                    {row.is_expiry_applicable &&
                                                    row.expiry_date
                                                        ? formatDisplayDate(
                                                              row.expiry_date,
                                                          )
                                                        : 'Non-expiring'}
                                                </div>
                                                <div className="text-xs text-muted-foreground">
                                                    {expiryCountdownLabel(row)}
                                                </div>
                                            </td>
                                            <td className="px-3 py-2">
                                                <Badge
                                                    variant="outline"
                                                    className={cn(
                                                        statusToneClass[
                                                            row.status
                                                        ],
                                                    )}
                                                >
                                                    {row.status_label}
                                                </Badge>
                                            </td>
                                            {permissions.can_view_amounts ? (
                                                <td className="px-3 py-2">
                                                    <div className="tabular-nums">
                                                        {row.document_amount
                                                            ? formatAmount(
                                                                  row.document_amount,
                                                              )
                                                            : '—'}
                                                    </div>
                                                    <div className="text-xs text-muted-foreground">
                                                        {row.vendor_name ??
                                                            (row.payment_status ===
                                                            'paid'
                                                                ? 'Paid'
                                                                : '—')}
                                                    </div>
                                                </td>
                                            ) : null}
                                            <td className="px-3 py-2">
                                                {row.attachment
                                                    ?.download_url ? (
                                                    <Button
                                                        asChild
                                                        size="sm"
                                                        variant="outline"
                                                    >
                                                        <a
                                                            href={
                                                                row.attachment
                                                                    .download_url
                                                            }
                                                        >
                                                            <Download className="size-3.5" />
                                                            File
                                                        </a>
                                                    </Button>
                                                ) : (
                                                    <span className="text-xs text-muted-foreground">
                                                        —
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-3 py-2 text-right">
                                                <div className="flex flex-wrap justify-end gap-1">
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        title="Version History & Reminder Schedule"
                                                        onClick={() =>
                                                            openHistory(row)
                                                        }
                                                    >
                                                        <History className="size-3.5" />
                                                    </Button>
                                                    {permissions.can_manage &&
                                                    row.is_current ? (
                                                        <>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="secondary"
                                                                onClick={() =>
                                                                    openRenew(
                                                                        row,
                                                                    )
                                                                }
                                                            >
                                                                <RefreshCw className="size-3.5" />
                                                                Renew
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="outline"
                                                                title="Toggle Renewal Pending"
                                                                onClick={() =>
                                                                    setPendingToggleTarget(
                                                                        row,
                                                                    )
                                                                }
                                                            >
                                                                <Clock className="size-3.5" />
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="outline"
                                                                title="Edit document"
                                                                onClick={() =>
                                                                    openEdit(
                                                                        row,
                                                                    )
                                                                }
                                                            >
                                                                <Pencil className="size-3.5" />
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="outline"
                                                                className="text-destructive"
                                                                title="Delete document"
                                                                onClick={() =>
                                                                    setDeleteTarget(
                                                                        row,
                                                                    )
                                                                }
                                                            >
                                                                <Trash2 className="size-3.5" />
                                                            </Button>
                                                        </>
                                                    ) : null}
                                                </div>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        baseUrl={links.index}
                        meta={documents.meta}
                        query={{
                            q: filters.q || undefined,
                            vehicle_id: filters.vehicle_id || undefined,
                            vehicle_document_type_id:
                                filters.vehicle_document_type_id || undefined,
                            status: filters.status || undefined,
                            expiry_from: filters.expiry_from || undefined,
                            expiry_to: filters.expiry_to || undefined,
                            include_superseded: filters.include_superseded
                                ? 1
                                : undefined,
                        }}
                    />
                </AppIndexListCard>
            </AppIndexPage>

            {/* Register Document Modal */}
            <Dialog
                open={registerOpen}
                onOpenChange={(open) => {
                    setRegisterOpen(open);
                    if (!open) {
                        resetVahanRegisterState();
                    }
                }}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>Register Vehicle Document</DialogTitle>
                        <DialogDescription>
                            Record registration, insurance, fitness, permit,
                            PUC, or tax certificates for an Own Vehicle.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitRegister} className="space-y-3">
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1">
                                <Label htmlFor="reg-vehicle">Vehicle</Label>
                                <select
                                    id="reg-vehicle"
                                    required
                                    value={registerForm.data.vehicle_id}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'vehicle_id',
                                            e.target.value,
                                        )
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                >
                                    <option value="">Select Own Vehicle</option>
                                    {vehicles.map((v) => (
                                        <option key={v.id} value={v.id}>
                                            {v.registration_number}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={registerForm.errors.vehicle_id}
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="reg-type">Document Type</Label>
                                <select
                                    id="reg-type"
                                    required
                                    value={
                                        registerForm.data
                                            .vehicle_document_type_id
                                    }
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'vehicle_document_type_id',
                                            e.target.value,
                                        )
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                >
                                    {activeTypes.map((t) => (
                                        <option key={t.id} value={t.id}>
                                            {t.name}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={
                                        registerForm.errors
                                            .vehicle_document_type_id
                                    }
                                />
                            </div>
                        </div>

                        {vehicleLookupAvailable ? (
                            <div className="space-y-2 rounded-md border border-border p-3">
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        checked={fetchFromVahan}
                                        onChange={(event) => {
                                            const checked =
                                                event.target.checked;
                                            setFetchFromVahan(checked);
                                            if (!checked) {
                                                vahanRequestId.current += 1;
                                                lastAppliedVahanTypeId.current =
                                                    '';
                                                setVahanSuggestion(null);
                                                setVahanReviewOpen(false);
                                                setVahanSelected({});
                                                setVahanMessage(null);
                                                setVahanLoading(false);
                                            }
                                        }}
                                    />
                                    Fetch Vehicle Details from VAHAN
                                </label>
                                {fetchFromVahan && vahanLoading ? (
                                    <p className="text-xs text-muted-foreground">
                                        Fetching vehicle details from VAHAN…
                                    </p>
                                ) : null}
                                {vahanMessage ? (
                                    <p className="text-xs text-destructive">
                                        {vahanMessage}
                                    </p>
                                ) : null}
                                {fetchFromVahan &&
                                vahanSuggestion &&
                                vahanReviewOpen ? (
                                    <VahanReviewPanel
                                        fields={vahanDocumentFields}
                                        selected={vahanSelected}
                                        onSelectedChange={setVahanSelected}
                                        onApply={() =>
                                            applyVahanDocumentFields(
                                                vahanDocumentFields,
                                                vahanSelected,
                                            )
                                        }
                                    />
                                ) : null}
                            </div>
                        ) : null}

                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1">
                                <Label htmlFor="reg-doc-no">
                                    Document Number
                                </Label>
                                <Input
                                    id="reg-doc-no"
                                    required={
                                        selectedRegType?.is_number_required
                                    }
                                    value={registerForm.data.document_number}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'document_number',
                                            e.target.value,
                                        )
                                    }
                                />
                                <InputError
                                    message={
                                        registerForm.errors.document_number
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="reg-authority">
                                    Issuing Authority
                                </Label>
                                <Input
                                    id="reg-authority"
                                    value={registerForm.data.issuing_authority}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'issuing_authority',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="RTO / Insurer name"
                                />
                                <InputError
                                    message={
                                        registerForm.errors.issuing_authority
                                    }
                                />
                            </div>
                        </div>

                        <div className="grid gap-3 sm:grid-cols-3">
                            <div className="space-y-1">
                                <Label htmlFor="reg-issue">Issue Date</Label>
                                <Input
                                    id="reg-issue"
                                    type="date"
                                    value={registerForm.data.issue_date}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'issue_date',
                                            e.target.value,
                                        )
                                    }
                                />
                                <InputError
                                    message={registerForm.errors.issue_date}
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="reg-effective">
                                    Effective Date
                                </Label>
                                <Input
                                    id="reg-effective"
                                    type="date"
                                    value={registerForm.data.effective_date}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'effective_date',
                                            e.target.value,
                                        )
                                    }
                                />
                                <InputError
                                    message={registerForm.errors.effective_date}
                                />
                            </div>
                            {selectedRegType?.is_expiry_applicable !== false ? (
                                <div className="space-y-1">
                                    <Label htmlFor="reg-expiry">
                                        Expiry Date
                                    </Label>
                                    <Input
                                        id="reg-expiry"
                                        type="date"
                                        required={
                                            selectedRegType?.is_expiry_required
                                        }
                                        value={registerForm.data.expiry_date}
                                        onChange={(e) =>
                                            registerForm.setData(
                                                'expiry_date',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <InputError
                                        message={
                                            registerForm.errors.expiry_date
                                        }
                                    />
                                </div>
                            ) : (
                                <div className="flex items-end pb-2 text-xs text-muted-foreground">
                                    Expiry date not required for this document
                                    type.
                                </div>
                            )}
                        </div>

                        {permissions.can_view_amounts ? (
                            <div className="grid gap-3 sm:grid-cols-3">
                                <div className="space-y-1">
                                    <Label htmlFor="reg-amount">
                                        Document Fee / Amount
                                    </Label>
                                    <NumericInput
                                        decimals={2}
                                        min={0}
                                        id="reg-amount"
                                        required={
                                            registerPaymentRequired.amount
                                        }
                                        value={
                                            registerForm.data.document_amount
                                        }
                                        onChange={(value) =>
                                            registerForm.setData(
                                                'document_amount',
                                                value,
                                            )
                                        }
                                    />
                                    <InputError
                                        message={
                                            registerForm.errors.document_amount
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="reg-vendor">
                                        Vendor / Insurer
                                    </Label>
                                    <select
                                        id="reg-vendor"
                                        required={
                                            registerPaymentRequired.vendor
                                        }
                                        value={
                                            registerForm.data.vendor_party_id
                                        }
                                        onChange={(e) =>
                                            registerForm.setData(
                                                'vendor_party_id',
                                                e.target.value,
                                            )
                                        }
                                        className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                    >
                                        <option value="">None / Direct</option>
                                        {vendors.map((v) => (
                                            <option key={v.id} value={v.id}>
                                                {v.name}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError
                                        message={
                                            registerForm.errors.vendor_party_id
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="reg-pay-status">
                                        Payment Status
                                    </Label>
                                    <select
                                        id="reg-pay-status"
                                        value={registerForm.data.payment_status}
                                        onChange={(e) =>
                                            registerForm.setData(
                                                'payment_status',
                                                e.target.value,
                                            )
                                        }
                                        className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                    >
                                        <option value="na">Not Tracked</option>
                                        <option value="unpaid">
                                            Payable / Unpaid
                                        </option>
                                        <option value="paid">Paid</option>
                                    </select>
                                </div>
                            </div>
                        ) : null}

                        {permissions.can_view_amounts &&
                        registerForm.data.payment_status === 'paid' ? (
                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="space-y-1">
                                    <Label htmlFor="reg-bank">
                                        Bank / Cash Account
                                    </Label>
                                    <select
                                        id="reg-bank"
                                        required
                                        value={
                                            registerForm.data
                                                .bank_cash_account_id
                                        }
                                        onChange={(e) =>
                                            registerForm.setData(
                                                'bank_cash_account_id',
                                                e.target.value,
                                            )
                                        }
                                        className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                    >
                                        <option value="">Select Account</option>
                                        {bankAccounts.map((acc) => (
                                            <option key={acc.id} value={acc.id}>
                                                {acc.name}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError
                                        message={
                                            registerForm.errors
                                                .bank_cash_account_id
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="reg-mode">
                                        Payment Mode
                                    </Label>
                                    <select
                                        id="reg-mode"
                                        value={registerForm.data.payment_mode}
                                        onChange={(e) =>
                                            registerForm.setData(
                                                'payment_mode',
                                                e.target.value,
                                            )
                                        }
                                        className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                    >
                                        {paymentModes.map((m) => (
                                            <option
                                                key={m.value}
                                                value={m.value}
                                            >
                                                {m.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>
                        ) : null}

                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1">
                                <Label htmlFor="reg-file">
                                    Supporting Attachment
                                </Label>
                                <Input
                                    id="reg-file"
                                    aria-describedby="reg-file-hint"
                                    type="file"
                                    accept=".pdf,.jpg,.jpeg,.png,.webp"
                                    required={
                                        selectedRegType?.is_attachment_required
                                    }
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'file',
                                            e.target.files?.[0] ?? null,
                                        )
                                    }
                                />
                                <p
                                    id="reg-file-hint"
                                    className="text-xs text-muted-foreground"
                                >
                                    {ATTACHMENT_HINT}
                                </p>
                                <InputError
                                    message={registerForm.errors.file}
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="reg-reminders">
                                    Reminder Days Override
                                </Label>
                                <Input
                                    id="reg-reminders"
                                    placeholder={
                                        selectedRegType?.reminder_days.join(
                                            ', ',
                                        ) ?? '30, 15, 7, 1, 0'
                                    }
                                    value={
                                        registerForm.data.reminder_days_override
                                    }
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'reminder_days_override',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                        </div>

                        <div className="space-y-1">
                            <Label htmlFor="reg-remarks">Remarks</Label>
                            <Input
                                id="reg-remarks"
                                value={registerForm.data.remarks}
                                onChange={(e) =>
                                    registerForm.setData(
                                        'remarks',
                                        e.target.value,
                                    )
                                }
                            />
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setRegisterOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={registerForm.processing}
                            >
                                {registerForm.processing
                                    ? 'Saving…'
                                    : 'Save Document'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Renew Document Modal */}
            <Dialog
                open={renewTarget !== null}
                onOpenChange={(open) => !open && setRenewTarget(null)}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>
                            Renew {renewTarget?.document_type_name} ·{' '}
                            {renewTarget?.vehicle_registration_number}
                        </DialogTitle>
                        <DialogDescription>
                            Previous version v{renewTarget?.version} will be
                            preserved as Superseded. New version v
                            {(renewTarget?.version ?? 1) + 1} will activate and
                            recalculate expiry reminders.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitRenew} className="space-y-3">
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1">
                                <Label htmlFor="renew-no">
                                    New Document Number
                                </Label>
                                <Input
                                    id="renew-no"
                                    required={renewDocType?.is_number_required}
                                    value={renewForm.data.document_number}
                                    onChange={(e) =>
                                        renewForm.setData(
                                            'document_number',
                                            e.target.value,
                                        )
                                    }
                                />
                                <InputError
                                    message={renewForm.errors.document_number}
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="renew-auth">
                                    Issuing Authority
                                </Label>
                                <Input
                                    id="renew-auth"
                                    value={renewForm.data.issuing_authority}
                                    onChange={(e) =>
                                        renewForm.setData(
                                            'issuing_authority',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                        </div>

                        <div className="grid gap-3 sm:grid-cols-3">
                            <div className="space-y-1">
                                <Label htmlFor="renew-issue">Issue Date</Label>
                                <Input
                                    id="renew-issue"
                                    type="date"
                                    value={renewForm.data.issue_date}
                                    onChange={(e) =>
                                        renewForm.setData(
                                            'issue_date',
                                            e.target.value,
                                        )
                                    }
                                />
                                <InputError
                                    message={renewForm.errors.issue_date}
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="renew-eff">
                                    Effective Date
                                </Label>
                                <Input
                                    id="renew-eff"
                                    type="date"
                                    value={renewForm.data.effective_date}
                                    onChange={(e) =>
                                        renewForm.setData(
                                            'effective_date',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            {renewDocType?.is_expiry_applicable !== false ? (
                                <div className="space-y-1">
                                    <Label htmlFor="renew-exp">
                                        New Expiry Date
                                    </Label>
                                    <Input
                                        id="renew-exp"
                                        type="date"
                                        required={
                                            renewDocType?.is_expiry_required
                                        }
                                        value={renewForm.data.expiry_date}
                                        onChange={(e) =>
                                            renewForm.setData(
                                                'expiry_date',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <InputError
                                        message={renewForm.errors.expiry_date}
                                    />
                                </div>
                            ) : null}
                        </div>

                        {permissions.can_view_amounts ? (
                            <div className="grid gap-3 sm:grid-cols-3">
                                <div className="space-y-1">
                                    <Label htmlFor="renew-amount">
                                        Renewal Fee / Cost
                                    </Label>
                                    <NumericInput
                                        decimals={2}
                                        min={0}
                                        id="renew-amount"
                                        required={renewPaymentRequired.amount}
                                        value={renewForm.data.document_amount}
                                        onChange={(value) =>
                                            renewForm.setData(
                                                'document_amount',
                                                value,
                                            )
                                        }
                                    />
                                    <InputError
                                        message={
                                            renewForm.errors.document_amount
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="renew-vendor">
                                        Vendor / Insurer
                                    </Label>
                                    <select
                                        id="renew-vendor"
                                        required={renewPaymentRequired.vendor}
                                        value={renewForm.data.vendor_party_id}
                                        onChange={(e) =>
                                            renewForm.setData(
                                                'vendor_party_id',
                                                e.target.value,
                                            )
                                        }
                                        className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                    >
                                        <option value="">None / Direct</option>
                                        {vendors.map((v) => (
                                            <option key={v.id} value={v.id}>
                                                {v.name}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError
                                        message={
                                            renewForm.errors.vendor_party_id
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="renew-pay">
                                        Payment Status
                                    </Label>
                                    <select
                                        id="renew-pay"
                                        value={renewForm.data.payment_status}
                                        onChange={(e) =>
                                            renewForm.setData(
                                                'payment_status',
                                                e.target.value,
                                            )
                                        }
                                        className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                    >
                                        <option value="na">Not Tracked</option>
                                        <option value="unpaid">
                                            Payable / Unpaid
                                        </option>
                                        <option value="paid">Paid</option>
                                    </select>
                                </div>
                            </div>
                        ) : null}

                        {permissions.can_view_amounts &&
                        renewForm.data.payment_status === 'paid' ? (
                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="space-y-1">
                                    <Label htmlFor="renew-bank">
                                        Bank / Cash Account
                                    </Label>
                                    <select
                                        id="renew-bank"
                                        required
                                        value={
                                            renewForm.data.bank_cash_account_id
                                        }
                                        onChange={(e) =>
                                            renewForm.setData(
                                                'bank_cash_account_id',
                                                e.target.value,
                                            )
                                        }
                                        className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                    >
                                        <option value="">Select Account</option>
                                        {bankAccounts.map((acc) => (
                                            <option key={acc.id} value={acc.id}>
                                                {acc.name}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError
                                        message={
                                            renewForm.errors
                                                .bank_cash_account_id
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="renew-mode">
                                        Payment Mode
                                    </Label>
                                    <select
                                        id="renew-mode"
                                        value={renewForm.data.payment_mode}
                                        onChange={(e) =>
                                            renewForm.setData(
                                                'payment_mode',
                                                e.target.value,
                                            )
                                        }
                                        className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                    >
                                        {paymentModes.map((m) => (
                                            <option
                                                key={m.value}
                                                value={m.value}
                                            >
                                                {m.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>
                        ) : null}

                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1">
                                <Label htmlFor="renew-file">
                                    Renewed Document File
                                </Label>
                                <Input
                                    id="renew-file"
                                    aria-describedby="renew-file-hint"
                                    type="file"
                                    accept=".pdf,.jpg,.jpeg,.png,.webp"
                                    required={
                                        renewDocType?.is_attachment_required
                                    }
                                    onChange={(e) =>
                                        renewForm.setData(
                                            'file',
                                            e.target.files?.[0] ?? null,
                                        )
                                    }
                                />
                                <p
                                    id="renew-file-hint"
                                    className="text-xs text-muted-foreground"
                                >
                                    {ATTACHMENT_HINT}
                                </p>
                                <InputError message={renewForm.errors.file} />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="renew-remarks">Remarks</Label>
                                <Input
                                    id="renew-remarks"
                                    value={renewForm.data.remarks}
                                    onChange={(e) =>
                                        renewForm.setData(
                                            'remarks',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setRenewTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={renewForm.processing}
                            >
                                {renewForm.processing
                                    ? 'Renewing…'
                                    : 'Confirm & Renew Document'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Edit Document Modal */}
            <Dialog
                open={editTarget !== null}
                onOpenChange={(open) => !open && setEditTarget(null)}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                    <DialogHeader>
                        <DialogTitle>
                            Edit {editTarget?.document_type_name} ·{' '}
                            {editTarget?.vehicle_registration_number}
                        </DialogTitle>
                        <DialogDescription>
                            Edits require an audit remark. Use Renew Document to
                            create a new version when renewing.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitEdit} className="space-y-3">
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1">
                                <Label htmlFor="edit-no">Document Number</Label>
                                <Input
                                    id="edit-no"
                                    required={editDocType?.is_number_required}
                                    value={editForm.data.document_number}
                                    onChange={(e) =>
                                        editForm.setData(
                                            'document_number',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="edit-auth">
                                    Issuing Authority
                                </Label>
                                <Input
                                    id="edit-auth"
                                    value={editForm.data.issuing_authority}
                                    onChange={(e) =>
                                        editForm.setData(
                                            'issuing_authority',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                        </div>
                        <div className="grid gap-3 sm:grid-cols-3">
                            <div className="space-y-1">
                                <Label htmlFor="edit-issue">Issue Date</Label>
                                <Input
                                    id="edit-issue"
                                    type="date"
                                    value={editForm.data.issue_date}
                                    onChange={(e) =>
                                        editForm.setData(
                                            'issue_date',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="edit-eff">Effective Date</Label>
                                <Input
                                    id="edit-eff"
                                    type="date"
                                    value={editForm.data.effective_date}
                                    onChange={(e) =>
                                        editForm.setData(
                                            'effective_date',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            {editDocType?.is_expiry_applicable !== false ? (
                                <div className="space-y-1">
                                    <Label htmlFor="edit-exp">
                                        Expiry Date
                                    </Label>
                                    <Input
                                        id="edit-exp"
                                        required={
                                            editDocType?.is_expiry_required
                                        }
                                        type="date"
                                        value={editForm.data.expiry_date}
                                        onChange={(e) =>
                                            editForm.setData(
                                                'expiry_date',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <InputError
                                        message={editForm.errors.expiry_date}
                                    />
                                </div>
                            ) : null}
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="edit-file">
                                {isEditFileRequired
                                    ? 'Supporting Attachment'
                                    : 'Replace Attachment (optional)'}
                            </Label>
                            <Input
                                id="edit-file"
                                required={isEditFileRequired}
                                aria-describedby="edit-file-hint"
                                type="file"
                                accept=".pdf,.jpg,.jpeg,.png,.webp"
                                onChange={(e) =>
                                    editForm.setData(
                                        'file',
                                        e.target.files?.[0] ?? null,
                                    )
                                }
                            />
                            <p
                                id="edit-file-hint"
                                className="text-xs text-muted-foreground"
                            >
                                {ATTACHMENT_HINT}
                            </p>
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="edit-remark">Audit Remark</Label>
                            <Input
                                id="edit-remark"
                                required
                                value={editForm.data.remark}
                                onChange={(e) =>
                                    editForm.setData('remark', e.target.value)
                                }
                                placeholder="Reason for editing this document"
                            />
                            <InputError message={editForm.errors.remark} />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setEditTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={editForm.processing}
                            >
                                Save Changes
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* History & Reminder Schedule Modal */}
            <Dialog
                open={historyModal !== null}
                onOpenChange={(open) => !open && setHistoryModal(null)}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>
                            Document History ·{' '}
                            {historyModal?.doc.document_type_name}
                        </DialogTitle>
                        <DialogDescription>
                            Vehicle{' '}
                            {historyModal?.doc.vehicle_registration_number} ·
                            Complete preserved version history & scheduled
                            reminders
                        </DialogDescription>
                    </DialogHeader>
                    {historyModal?.loading ? (
                        <p className="py-6 text-center text-sm text-muted-foreground">
                            Loading version history…
                        </p>
                    ) : (
                        <div className="space-y-4">
                            <div>
                                <h4 className="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                    Document Versions (
                                    {historyModal?.versions.length ?? 0})
                                </h4>
                                <div className="divide-y divide-border rounded-lg border border-border">
                                    {historyModal?.versions.map((ver) => (
                                        <div
                                            key={ver.id}
                                            className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm"
                                        >
                                            <div>
                                                <div className="flex items-center gap-2 font-medium">
                                                    <span>v{ver.version}</span>
                                                    <Badge
                                                        variant="outline"
                                                        className={cn(
                                                            statusToneClass[
                                                                ver.status
                                                            ],
                                                        )}
                                                    >
                                                        {ver.status_label}
                                                    </Badge>
                                                    <span className="text-xs text-muted-foreground">
                                                        {ver.document_number ??
                                                            'No number'}
                                                    </span>
                                                </div>
                                                <div className="text-xs text-muted-foreground">
                                                    Issue:{' '}
                                                    {ver.issue_date
                                                        ? formatDisplayDate(
                                                              ver.issue_date,
                                                          )
                                                        : '—'}{' '}
                                                    · Expiry:{' '}
                                                    {ver.expiry_date
                                                        ? formatDisplayDate(
                                                              ver.expiry_date,
                                                          )
                                                        : 'Non-expiring'}
                                                    {permissions.can_view_amounts &&
                                                    ver.document_amount
                                                        ? ` · Fee: ${formatAmount(ver.document_amount)}`
                                                        : ''}
                                                </div>
                                            </div>
                                            {ver.attachment?.download_url ? (
                                                <Button
                                                    asChild
                                                    size="sm"
                                                    variant="outline"
                                                >
                                                    <a
                                                        href={
                                                            ver.attachment
                                                                .download_url
                                                        }
                                                    >
                                                        <Download className="size-3.5" />
                                                        Download
                                                    </a>
                                                </Button>
                                            ) : null}
                                        </div>
                                    ))}
                                </div>
                            </div>

                            {historyModal &&
                            historyModal.schedule.length > 0 ? (
                                <div>
                                    <h4 className="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                        Upcoming / Sent Expiry Reminders
                                    </h4>
                                    <div className="flex flex-wrap gap-2">
                                        {historyModal.schedule.map((item) => (
                                            <Badge
                                                key={`${item.lead_days}-${item.scheduled_date}`}
                                                variant={
                                                    item.already_sent
                                                        ? 'secondary'
                                                        : 'outline'
                                                }
                                            >
                                                {item.lead_days === 0
                                                    ? 'On Expiry'
                                                    : `${item.lead_days}d before`}
                                                :{' '}
                                                {formatDisplayDate(
                                                    item.scheduled_date,
                                                )}
                                                {item.already_sent
                                                    ? ' (Sent)'
                                                    : ''}
                                            </Badge>
                                        ))}
                                    </div>
                                </div>
                            ) : null}
                        </div>
                    )}
                </DialogContent>
            </Dialog>

            {/* Document Types & Policies Modal */}
            <Dialog open={typesModalOpen} onOpenChange={setTypesModalOpen}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
                    <DialogHeader>
                        <DialogTitle>
                            Configurable Vehicle Document Types
                        </DialogTitle>
                        <DialogDescription>
                            Configure expiry requirement, document number
                            requirement, attachment requirement, reminder lead
                            days, and trip/bilty compliance policy per type.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="space-y-4">
                        <div className="divide-y divide-border rounded-lg border border-border">
                            {documentTypes.map((dt) => (
                                <div
                                    key={dt.id}
                                    className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm"
                                >
                                    <div>
                                        <div className="flex items-center gap-2 font-medium">
                                            <span>{dt.name}</span>
                                            <Badge
                                                variant={
                                                    dt.is_active
                                                        ? 'secondary'
                                                        : 'outline'
                                                }
                                            >
                                                {dt.is_active
                                                    ? 'Active'
                                                    : 'Inactive'}
                                            </Badge>
                                            <Badge variant="outline">
                                                {dt.compliance_policy_label}
                                            </Badge>
                                        </div>
                                        <div className="text-xs text-muted-foreground">
                                            Expiry:{' '}
                                            {dt.is_expiry_applicable
                                                ? dt.is_expiry_required
                                                    ? 'Required'
                                                    : 'Optional'
                                                : 'Not applicable'}{' '}
                                            · Number:{' '}
                                            {dt.is_number_required
                                                ? 'Required'
                                                : 'Optional'}{' '}
                                            · Attachment:{' '}
                                            {dt.is_attachment_required
                                                ? 'Required'
                                                : 'Optional'}{' '}
                                            · Reminders:{' '}
                                            {dt.reminder_days.join(', ')}d
                                        </div>
                                    </div>
                                    <div className="flex items-center gap-1.5">
                                        <select
                                            aria-label={`Compliance policy for ${dt.name}`}
                                            value={dt.compliance_policy}
                                            onChange={(e) => {
                                                router.patch(
                                                    dt.links.update,
                                                    {
                                                        compliance_policy:
                                                            e.target.value,
                                                        remark: `Set ${dt.name} compliance policy to ${e.target.value}`,
                                                    },
                                                    { preserveScroll: true },
                                                );
                                            }}
                                            className="h-8 rounded-md border border-input bg-background px-2 text-xs"
                                        >
                                            {compliancePolicies.map((cp) => (
                                                <option
                                                    key={cp.value}
                                                    value={cp.value}
                                                >
                                                    {cp.label}
                                                </option>
                                            ))}
                                        </select>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                router.patch(
                                                    dt.links.update,
                                                    {
                                                        is_active:
                                                            !dt.is_active,
                                                        remark: dt.is_active
                                                            ? `Deactivate ${dt.name}`
                                                            : `Activate ${dt.name}`,
                                                    },
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            {dt.is_active
                                                ? 'Deactivate'
                                                : 'Activate'}
                                        </Button>
                                    </div>
                                </div>
                            ))}
                        </div>

                        <form
                            onSubmit={submitCreateType}
                            className="space-y-3 rounded-lg border border-border bg-muted/20 p-3"
                        >
                            <h4 className="text-sm font-medium">
                                Add Custom Document Type
                            </h4>
                            <div className="grid gap-3 sm:grid-cols-3">
                                <div className="space-y-1">
                                    <Label htmlFor="dt-name">Type Name</Label>
                                    <Input
                                        id="dt-name"
                                        required
                                        value={typeCreateForm.data.name}
                                        onChange={(e) =>
                                            typeCreateForm.setData(
                                                'name',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="e.g. Hazmat Permit"
                                    />
                                    <InputError
                                        message={typeCreateForm.errors.name}
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="dt-reminders">
                                        Reminder Days
                                    </Label>
                                    <Input
                                        id="dt-reminders"
                                        value={
                                            typeCreateForm.data.reminder_days
                                        }
                                        onChange={(e) =>
                                            typeCreateForm.setData(
                                                'reminder_days',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="dt-policy" required>
                                        Compliance Policy
                                    </Label>
                                    <select
                                        id="dt-policy"
                                        value={
                                            typeCreateForm.data
                                                .compliance_policy
                                        }
                                        onChange={(e) =>
                                            typeCreateForm.setData(
                                                'compliance_policy',
                                                e.target.value as
                                                    | 'ignore'
                                                    | 'warn'
                                                    | 'block',
                                            )
                                        }
                                        className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                    >
                                        {compliancePolicies.map((cp) => (
                                            <option
                                                key={cp.value}
                                                value={cp.value}
                                            >
                                                {cp.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>
                            <div className="flex flex-wrap gap-4 text-xs">
                                <label className="flex items-center gap-1.5">
                                    <input
                                        type="checkbox"
                                        checked={
                                            typeCreateForm.data
                                                .is_expiry_applicable
                                        }
                                        onChange={(e) =>
                                            typeCreateForm.setData(
                                                'is_expiry_applicable',
                                                e.target.checked,
                                            )
                                        }
                                    />
                                    Expiry Applicable
                                </label>
                                <label className="flex items-center gap-1.5">
                                    <input
                                        type="checkbox"
                                        checked={
                                            typeCreateForm.data
                                                .is_expiry_required
                                        }
                                        disabled={
                                            !typeCreateForm.data
                                                .is_expiry_applicable
                                        }
                                        onChange={(e) =>
                                            typeCreateForm.setData(
                                                'is_expiry_required',
                                                e.target.checked,
                                            )
                                        }
                                    />
                                    Expiry Required
                                </label>
                                <label className="flex items-center gap-1.5">
                                    <input
                                        type="checkbox"
                                        checked={
                                            typeCreateForm.data
                                                .is_number_required
                                        }
                                        onChange={(e) =>
                                            typeCreateForm.setData(
                                                'is_number_required',
                                                e.target.checked,
                                            )
                                        }
                                    />
                                    Number Required
                                </label>
                                <label className="flex items-center gap-1.5">
                                    <input
                                        type="checkbox"
                                        checked={
                                            typeCreateForm.data
                                                .is_attachment_required
                                        }
                                        onChange={(e) =>
                                            typeCreateForm.setData(
                                                'is_attachment_required',
                                                e.target.checked,
                                            )
                                        }
                                    />
                                    Attachment Required
                                </label>
                            </div>
                            <Button
                                type="submit"
                                size="sm"
                                variant="primary"
                                disabled={typeCreateForm.processing}
                            >
                                Add Document Type
                            </Button>
                        </form>
                    </div>
                </DialogContent>
            </Dialog>

            {/* Renewal Pending Toggle Dialog */}
            <MasterAuditRemarkDialog
                open={pendingToggleTarget !== null}
                onOpenChange={(open) => !open && setPendingToggleTarget(null)}
                title={
                    pendingToggleTarget?.is_renewal_pending
                        ? 'Clear Renewal Pending status?'
                        : 'Mark Document as Renewal Pending?'
                }
                description={`${pendingToggleTarget?.document_type_name ?? ''} · ${pendingToggleTarget?.vehicle_registration_number ?? ''}`}
                consequences={[
                    'Updates the derived status until the renewed document is uploaded.',
                ]}
                onConfirm={(remark) => {
                    if (!pendingToggleTarget) {
                        return;
                    }
                    router.patch(
                        pendingToggleTarget.links.renewalPending,
                        {
                            is_renewal_pending:
                                !pendingToggleTarget.is_renewal_pending,
                            remark,
                        },
                        { onSuccess: () => setPendingToggleTarget(null) },
                    );
                }}
            />

            {/* Soft Delete Document Dialog */}
            <MasterAuditRemarkDialog
                open={deleteTarget !== null}
                onOpenChange={(open) => !open && setDeleteTarget(null)}
                title="Delete Vehicle Document?"
                description={`${deleteTarget?.document_type_name ?? ''} · ${deleteTarget?.vehicle_registration_number ?? ''}`}
                consequences={[
                    'Soft-deletes this document from active registers while preserving audit history and storage accounting.',
                ]}
                onConfirm={(remark) => {
                    if (!deleteTarget) {
                        return;
                    }
                    router.delete(deleteTarget.links.destroy, {
                        data: { remark },
                        onSuccess: () => setDeleteTarget(null),
                    });
                }}
            />
        </>
    );
}
