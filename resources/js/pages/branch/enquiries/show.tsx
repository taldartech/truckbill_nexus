import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeft,
    ChevronDown,
    ChevronUp,
    Edit3,
    ExternalLink,
    FileText,
    Link2,
    Send,
    Truck,
} from 'lucide-react';
import { useState } from 'react';
import { DocumentCommunicationPanel } from '@/components/communications/document-communication-panel';
import { BookingDetailsSection } from '@/components/enquiries/booking-details-section';
import { FinalizeTransporterDialog } from '@/components/enquiries/finalize-transporter-dialog';
import { QuotationComparisonSection } from '@/components/enquiries/quotation-comparison-table';
import { QuotationDialog } from '@/components/enquiries/quotation-dialog';
import { RequestQuotationsDialog } from '@/components/enquiries/request-quotations-dialog';
import type {
    BookingDetailsPayload,
    EnquiryQuotationItem,
    EnquiryWorkspaceData,
    NamedMasterOption,
    QuotationCommContext,
    WorkspaceCapabilities,
    WorkspaceMasterData,
} from '@/components/enquiries/types';
import type { VehicleQuickCreateCatalogues } from '@/components/masters/quick-create-vehicle-sheet';
import { PageShell } from '@/components/page-shell';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
import type { VehicleSelectOption } from '@/components/searchable-vehicle-select';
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
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDate, formatDisplayDateTime } from '@/lib/dates';
import { formatInr } from '@/lib/money';
import type { DocumentCommunicationSummary } from '@/components/communications/types';

type Props = {
    company: { id: string; name: string };
    branch: { id: string; name: string };
    enquiry: EnquiryWorkspaceData;
    customers: PartyOption[];
    consignors: PartyOption[];
    consignees: PartyOption[];
    drivers: PartyOption[];
    vehicles: VehicleSelectOption[];
    goods_types: NamedMasterOption[];
    package_types: NamedMasterOption[];
    vehicle_types: NamedMasterOption[];
    rate_type_options: { value: string; label: string }[];
    vehicle_quick_create: VehicleQuickCreateCatalogues;
    branches: { id: string; name: string }[];
    assignable_users: { id: number; name: string; email: string | null }[];
    booking_details: BookingDetailsPayload | null;
    quotation_comm: QuotationCommContext;
    capabilities: WorkspaceCapabilities;
    urls: Record<string, string | null | undefined>;
    communication?: DocumentCommunicationSummary | null;
};

export default function BranchEnquiryShow({
    branch,
    enquiry,
    customers,
    consignors,
    consignees,
    drivers,
    vehicles,
    goods_types,
    package_types,
    vehicle_types,
    rate_type_options,
    vehicle_quick_create,
    assignable_users,
    booking_details,
    quotation_comm,
    capabilities,
    urls,
    communication,
}: Props) {
    const { flash } = usePage<{
        flash?: { success?: string | null };
    }>().props;

    const [requestQuotationsOpen, setRequestQuotationsOpen] = useState(false);
    const [quotationDialogOpen, setQuotationDialogOpen] = useState(false);
    const [editingQuotation, setEditingQuotation] =
        useState<EnquiryQuotationItem | null>(null);
    const [prefillTransporter, setPrefillTransporter] = useState<{
        id: string;
        name: string;
    } | null>(null);

    const [finalizeDialogOpen, setFinalizeDialogOpen] = useState(false);
    const [finalizeTargetQuotation, setFinalizeTargetQuotation] =
        useState<EnquiryQuotationItem | null>(null);
    const [isChangingTransporter, setIsChangingTransporter] = useState(false);

    const [editDetailsOpen, setEditDetailsOpen] = useState(false);
    const [editPartyName, setEditPartyName] = useState(
        enquiry.party_name ?? '',
    );
    const [editVehicleTypeId, setEditVehicleTypeId] = useState(
        enquiry.vehicle_type_id ?? '',
    );
    const [editLoadingDate, setEditLoadingDate] = useState(
        enquiry.expected_loading_date ?? '',
    );
    const [editInstructions, setEditInstructions] = useState(
        enquiry.instructions ?? '',
    );
    const [editSpecialReqs, setEditSpecialReqs] = useState(
        enquiry.special_requirements ?? '',
    );
    const [editRemark, setEditRemark] = useState('');

    const [linkCustomerId, setLinkCustomerId] = useState(
        enquiry.customer_party_id ?? '',
    );
    const [statusActionOpen, setStatusActionOpen] = useState(false);
    const [targetStatus, setTargetStatus] = useState<
        'on_hold' | 'cancelled' | 'rejected' | 'new'
    >('on_hold');
    const [statusRemark, setStatusRemark] = useState('');

    const [assignUserId, setAssignUserId] = useState(
        enquiry.assigned_user_id ? String(enquiry.assigned_user_id) : '',
    );
    const [assignRemark, setAssignRemark] = useState('');

    const [historyExpanded, setHistoryExpanded] = useState(false);

    const isClosed = ['converted', 'cancelled', 'rejected'].includes(
        enquiry.status,
    );

    const masters: WorkspaceMasterData = {
        customers,
        consignors,
        consignees,
        drivers,
        vehicles,
        goods_types,
        package_types,
        vehicle_types,
        rate_type_options,
        vehicle_quick_create,
        urls,
    };

    const handlePrimaryAction = () => {
        switch (enquiry.primary_action.key) {
            case 'request_quotations':
                if (capabilities.request_quotations) {
                    setRequestQuotationsOpen(true);
                }
                break;
            case 'record_quotation':
                if (capabilities.record_quotations) {
                    setEditingQuotation(null);
                    setPrefillTransporter(null);
                    setQuotationDialogOpen(true);
                }
                break;
            case 'finalize_transporter': {
                const target =
                    enquiry.quotations.find((q) => q.is_lowest_comparable) ??
                    enquiry.quotations[0] ??
                    null;
                if (target && capabilities.finalize_transporter) {
                    setFinalizeTargetQuotation(target);
                    setIsChangingTransporter(false);
                    setFinalizeDialogOpen(true);
                } else {
                    document
                        .getElementById('quotations')
                        ?.scrollIntoView({ behavior: 'smooth' });
                }
                break;
            }
            case 'complete_booking_details':
                document
                    .getElementById('booking-details')
                    ?.scrollIntoView({ behavior: 'smooth' });
                break;
            case 'view_booking':
                document
                    .getElementById('linked-documents')
                    ?.scrollIntoView({ behavior: 'smooth' });
                break;
        }
    };

    const handleSaveEnquiryEdit = (e: React.FormEvent) => {
        e.preventDefault();
        if (!urls.update) {
            return;
        }
        router.patch(
            urls.update,
            {
                party_name: editPartyName || null,
                vehicle_type_id: editVehicleTypeId || undefined,
                vehicle_quantity: enquiry.vehicle_quantity ?? 1,
                expected_loading_date: editLoadingDate || null,
                instructions: editInstructions || null,
                special_requirements: editSpecialReqs || null,
                remark: editRemark,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setEditDetailsOpen(false);
                    setEditRemark('');
                },
            },
        );
    };

    const handleLinkCustomer = () => {
        if (!urls.link_customer || !linkCustomerId) {
            return;
        }
        router.post(
            urls.link_customer,
            {
                customer_party_id: linkCustomerId,
                remark: 'Linked existing Customer Master from Enquiry Workspace',
            },
            { preserveScroll: true },
        );
    };

    const handleStatusChange = (e: React.FormEvent) => {
        e.preventDefault();
        if (!urls.status) {
            return;
        }
        router.post(
            urls.status,
            {
                status: targetStatus,
                remark: statusRemark,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setStatusActionOpen(false);
                    setStatusRemark('');
                },
            },
        );
    };

    const handleAssignSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        if (!urls.assign) {
            return;
        }
        router.post(
            urls.assign,
            {
                to_assigned_user_id: assignUserId ? Number(assignUserId) : null,
                remark: assignRemark,
            },
            {
                preserveScroll: true,
                onSuccess: () => setAssignRemark(''),
            },
        );
    };

    return (
        <>
            <Head title={`${enquiry.enquiry_number} · ${branch.name}`} />
            <PageShell>
                <div className="space-y-5">
                    {/* Compact Page Header (§13) */}
                    <div className="flex flex-wrap items-center justify-between gap-4 rounded-xl border bg-card p-5">
                        <div className="space-y-1.5">
                            <div className="flex flex-wrap items-center gap-2">
                                <Link
                                    href={urls.index ?? '/enquiries'}
                                    className="inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground"
                                >
                                    <ArrowLeft className="size-3.5" />
                                    Enquiries
                                </Link>
                                <span className="text-muted-foreground">/</span>
                                <h1 className="font-mono text-xl font-bold">
                                    {enquiry.enquiry_number}
                                </h1>
                                <WorkspaceStatusBadge
                                    status={enquiry.status_label}
                                />
                                <Badge variant="outline">
                                    {enquiry.source_label}
                                </Badge>
                            </div>
                            <div className="flex flex-wrap gap-4 text-xs text-muted-foreground">
                                <span>
                                    Received:{' '}
                                    <strong className="text-foreground">
                                        {formatDisplayDateTime(
                                            enquiry.received_at ??
                                                enquiry.enquiry_date,
                                        )}
                                    </strong>
                                </span>
                                <span>
                                    Customer:{' '}
                                    <strong className="text-foreground">
                                        {enquiry.party_label}
                                    </strong>
                                </span>
                                <span>
                                    Route:{' '}
                                    <strong className="text-foreground">
                                        {enquiry.route_label}
                                    </strong>
                                </span>
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            {!isClosed && capabilities.edit ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() => setStatusActionOpen(true)}
                                >
                                    Hold / Cancel
                                </Button>
                            ) : null}

                            <Button
                                type="button"
                                size="sm"
                                onClick={handlePrimaryAction}
                            >
                                {enquiry.primary_action.key ===
                                'request_quotations' ? (
                                    <Send className="mr-1.5 size-3.5" />
                                ) : enquiry.primary_action.key ===
                                  'complete_booking_details' ? (
                                    <Truck className="mr-1.5 size-3.5" />
                                ) : null}
                                {enquiry.primary_action.label}
                            </Button>
                        </div>
                    </div>

                    {flash?.success ? (
                        <div
                            role="status"
                            className="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-900"
                        >
                            {flash.success}
                        </div>
                    ) : null}

                    {/* Customer Master Resolution Banner when API enquiry wasn't auto-matched (§9) */}
                    {!isClosed &&
                    !enquiry.customer_party_id &&
                    capabilities.edit ? (
                        <div className="rounded-xl border border-amber-300 bg-amber-50/70 p-4">
                            <div className="flex flex-col gap-3 md:flex-row md:items-end md:justify-between">
                                <div className="space-y-1">
                                    <div className="flex items-center gap-1.5 text-sm font-semibold text-amber-950">
                                        <AlertTriangle className="size-4 text-amber-700" />
                                        Customer Master Not Linked
                                    </div>
                                    <p className="text-xs text-amber-900">
                                        Submitted details:{' '}
                                        {[
                                            enquiry.external_business_name ??
                                                enquiry.external_customer_name ??
                                                enquiry.party_name,
                                            enquiry.external_customer_phone,
                                            enquiry.external_customer_email,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ') ||
                                            'External API enquiry'}
                                        . Select or Quick Add the authorized
                                        Customer Master before booking
                                        conversion.
                                    </p>
                                </div>
                                <div className="flex flex-wrap items-end gap-2">
                                    <div className="w-72">
                                        <SearchablePartySelect
                                            id="link-customer-select"
                                            name="link_customer_party_id"
                                            label="Customer Master"
                                            role="customer"
                                            createRole="customer"
                                            options={customers}
                                            searchUrl={urls.parties_options}
                                            createStoreUrl={urls.parties_store}
                                            value={linkCustomerId}
                                            onValueChange={setLinkCustomerId}
                                        />
                                    </div>
                                    <Button
                                        type="button"
                                        size="sm"
                                        disabled={!linkCustomerId}
                                        onClick={handleLinkCustomer}
                                    >
                                        <Link2 className="mr-1.5 size-3.5" />
                                        Link Customer
                                    </Button>
                                </div>
                            </div>
                        </div>
                    ) : null}

                    {/* 1. Enquiry Details (§14) */}
                    <section className="space-y-3 rounded-xl border bg-card p-5">
                        <div className="flex items-center justify-between border-b pb-3">
                            <h2 className="text-base font-semibold">
                                Enquiry Details
                            </h2>
                            {!isClosed && capabilities.edit ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() => setEditDetailsOpen(true)}
                                >
                                    <Edit3 className="mr-1.5 size-3.5" />
                                    Edit Details
                                </Button>
                            ) : null}
                        </div>

                        <div className="grid gap-4 text-sm md:grid-cols-2">
                            <div className="space-y-2.5">
                                <div>
                                    <span className="text-xs text-muted-foreground">
                                        Customer
                                    </span>
                                    <div className="font-medium">
                                        {enquiry.customer_name ||
                                            enquiry.party_label}
                                    </div>
                                </div>
                                <div>
                                    <span className="text-xs text-muted-foreground">
                                        Contact Information
                                    </span>
                                    <div>
                                        {[
                                            enquiry.external_contact_person_name ??
                                                enquiry.external_customer_name,
                                            enquiry.customer_mobile ??
                                                enquiry.external_customer_phone,
                                            enquiry.customer_email ??
                                                enquiry.external_customer_email,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ') || '—'}
                                    </div>
                                </div>
                                <div>
                                    <span className="text-xs text-muted-foreground">
                                        From & To Route
                                    </span>
                                    <div className="font-medium">
                                        {enquiry.route_label}
                                    </div>
                                </div>
                                <div>
                                    <span className="text-xs text-muted-foreground">
                                        External Reference
                                    </span>
                                    <div>
                                        {enquiry.external_reference || '—'}
                                    </div>
                                </div>
                            </div>

                            <div className="space-y-2.5">
                                <div>
                                    <span className="text-xs text-muted-foreground">
                                        Goods & Weight
                                    </span>
                                    <div className="font-medium">
                                        {[
                                            enquiry.goods_type_name,
                                            enquiry.goods[0]?.goods_description,
                                            enquiry.weight_mt
                                                ? `${enquiry.weight_mt} MT`
                                                : null,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ') || '—'}
                                    </div>
                                </div>
                                <div>
                                    <span className="text-xs text-muted-foreground">
                                        Vehicle Requirements
                                    </span>
                                    <div className="font-medium">
                                        {enquiry.vehicle_type_name ||
                                            'Any Vehicle'}{' '}
                                        × {enquiry.vehicle_quantity}
                                    </div>
                                </div>
                                <div>
                                    <span className="text-xs text-muted-foreground">
                                        Expected Loading Date
                                    </span>
                                    <div>
                                        {formatDisplayDate(
                                            enquiry.expected_loading_date,
                                        )}
                                    </div>
                                </div>
                                <div>
                                    <span className="text-xs text-muted-foreground">
                                        Special Requirements & Remarks
                                    </span>
                                    <div>
                                        {[
                                            enquiry.special_requirements,
                                            enquiry.instructions,
                                        ]
                                            .filter(Boolean)
                                            .join(' | ') || '—'}
                                    </div>
                                </div>
                            </div>
                        </div>
                    </section>

                    {/* 2. Transporter Quotations (§16–§30) */}
                    <QuotationComparisonSection
                        enquiry={enquiry}
                        capabilities={capabilities}
                        onOpenRequestQuotations={() =>
                            setRequestQuotationsOpen(true)
                        }
                        onOpenRecordQuotation={(prefill) => {
                            setEditingQuotation(null);
                            setPrefillTransporter(prefill ?? null);
                            setQuotationDialogOpen(true);
                        }}
                        onOpenReviseQuotation={(quote) => {
                            setPrefillTransporter(null);
                            setEditingQuotation(quote);
                            setQuotationDialogOpen(true);
                        }}
                        onOpenFinalizeTransporter={(quote, isChange) => {
                            setFinalizeTargetQuotation(quote);
                            setIsChangingTransporter(isChange);
                            setFinalizeDialogOpen(true);
                        }}
                    />

                    {/* 3. Booking Details (§31–§42 — visible ONLY after transporter finalization, pre-conversion) */}
                    {enquiry.status !== 'converted' &&
                    booking_details !== null ? (
                        <BookingDetailsSection
                            enquiry={enquiry}
                            bookingDetails={booking_details}
                            masters={masters}
                            capabilities={capabilities}
                            commContext={quotation_comm}
                        />
                    ) : null}

                    {/* 4. Linked Documents (§44 — visible ONLY after conversion) */}
                    {enquiry.status === 'converted' && enquiry.conversion ? (
                        <section
                            id="linked-documents"
                            className="space-y-4 rounded-xl border border-emerald-200 bg-emerald-50/30 p-5"
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <h2 className="text-base font-semibold">
                                        Linked Operational Booking
                                    </h2>
                                    <p className="text-xs text-muted-foreground">
                                        Converted on{' '}
                                        {formatDisplayDateTime(
                                            enquiry.conversion.converted_at,
                                        )}
                                        . All enquiry and quotation history is
                                        preserved.
                                    </p>
                                </div>
                                <WorkspaceStatusBadge status="Converted" />
                            </div>

                            <div className="grid gap-4 md:grid-cols-2">
                                {enquiry.conversion.bilties.map((bilty) => (
                                    <div
                                        key={bilty.id}
                                        className="flex items-center justify-between rounded-lg border bg-background p-4"
                                    >
                                        <div className="space-y-1">
                                            <div className="text-xs text-muted-foreground">
                                                Bilty (Unified LR)
                                            </div>
                                            <div className="font-mono text-base font-bold">
                                                {bilty.lr_number}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                Date:{' '}
                                                {formatDisplayDate(
                                                    bilty.lr_date,
                                                )}
                                                {capabilities.view_freight &&
                                                bilty.freight_total
                                                    ? ` · Customer Freight: ${formatInr(bilty.freight_total)}`
                                                    : ''}
                                            </div>
                                        </div>
                                        <Button
                                            asChild
                                            size="sm"
                                            variant="default"
                                        >
                                            <Link href={bilty.show_url}>
                                                <FileText className="mr-1.5 size-3.5" />
                                                View Bilty
                                                <ExternalLink className="ml-1.5 size-3" />
                                            </Link>
                                        </Button>
                                    </div>
                                ))}

                                {enquiry.conversion.lorry_hires.map((hire) => (
                                    <div
                                        key={hire.id}
                                        className="flex items-center justify-between rounded-lg border bg-background p-4"
                                    >
                                        <div className="space-y-1">
                                            <div className="text-xs text-muted-foreground">
                                                Lorry Hire
                                            </div>
                                            <div className="font-mono text-base font-bold">
                                                {hire.hire_number}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                Status: {hire.status}
                                                {capabilities.view_freight &&
                                                hire.freight_total
                                                    ? ` · Transporter Freight: ${formatInr(hire.freight_total)}`
                                                    : ''}
                                            </div>
                                        </div>
                                        <Button
                                            asChild
                                            size="sm"
                                            variant="default"
                                        >
                                            <Link href={hire.show_url}>
                                                <Truck className="mr-1.5 size-3.5" />
                                                View Lorry Hire
                                                <ExternalLink className="ml-1.5 size-3" />
                                            </Link>
                                        </Button>
                                    </div>
                                ))}
                            </div>
                        </section>
                    ) : null}

                    {/* 5. Secondary Collapsible Activity & Communication History (§13, §52–§53) */}
                    <section className="rounded-xl border bg-card">
                        <button
                            type="button"
                            onClick={() => setHistoryExpanded((v) => !v)}
                            className="flex w-full items-center justify-between px-5 py-3 text-left text-sm font-medium hover:bg-muted/30"
                        >
                            <span>
                                Activity & Communication History (
                                {enquiry.status_history.length} events ·{' '}
                                {enquiry.transporter_requests.length +
                                    enquiry.pending_details_requests
                                        .length}{' '}
                                transporter communications)
                            </span>
                            {historyExpanded ? (
                                <ChevronUp className="size-4 text-muted-foreground" />
                            ) : (
                                <ChevronDown className="size-4 text-muted-foreground" />
                            )}
                        </button>

                        {historyExpanded ? (
                            <div className="space-y-5 border-t p-5">
                                {capabilities.assign && !isClosed ? (
                                    <form
                                        onSubmit={handleAssignSubmit}
                                        className="flex flex-wrap items-end gap-3 rounded-lg border bg-muted/20 p-3"
                                    >
                                        <div className="space-y-1">
                                            <Label
                                                htmlFor="assign-user"
                                                className="text-xs"
                                            >
                                                Assigned Operator
                                            </Label>
                                            <select
                                                id="assign-user"
                                                value={assignUserId}
                                                onChange={(e) =>
                                                    setAssignUserId(
                                                        e.target.value,
                                                    )
                                                }
                                                className="h-9 rounded-md border border-input bg-background px-2.5 text-sm"
                                            >
                                                <option value="">
                                                    Unassigned
                                                </option>
                                                {assignable_users.map((u) => (
                                                    <option
                                                        key={u.id}
                                                        value={String(u.id)}
                                                    >
                                                        {u.name}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                        <div className="min-w-60 flex-1 space-y-1">
                                            <Label
                                                htmlFor="assign-remark"
                                                className="text-xs"
                                            >
                                                Assignment Remark
                                            </Label>
                                            <Input
                                                id="assign-remark"
                                                value={assignRemark}
                                                onChange={(e) =>
                                                    setAssignRemark(
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="Reason for assignment..."
                                                required
                                            />
                                        </div>
                                        <Button
                                            type="submit"
                                            size="sm"
                                            variant="outline"
                                            disabled={!assignRemark.trim()}
                                        >
                                            Update Assignee
                                        </Button>
                                    </form>
                                ) : null}

                                {enquiry.pending_details_requests.length > 0 ? (
                                    <div className="space-y-2">
                                        <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                            Pending Booking Details Requests
                                        </h3>
                                        <div className="divide-y rounded-lg border text-xs">
                                            {enquiry.pending_details_requests.map(
                                                (req) => (
                                                    <div
                                                        key={req.id}
                                                        className="flex flex-wrap items-center justify-between gap-2 px-3 py-2"
                                                    >
                                                        <div>
                                                            <span className="font-medium">
                                                                {
                                                                    req.transporter_name
                                                                }
                                                            </span>{' '}
                                                            ·{' '}
                                                            {req.channel.toUpperCase()}{' '}
                                                            ·{' '}
                                                            {formatDisplayDateTime(
                                                                req.requested_at,
                                                            )}
                                                            <div className="text-muted-foreground">
                                                                Fields:{' '}
                                                                {req.requested_fields.join(
                                                                    ', ',
                                                                )}
                                                            </div>
                                                        </div>
                                                        <WorkspaceStatusBadge
                                                            status={
                                                                req.delivery_status
                                                            }
                                                        />
                                                    </div>
                                                ),
                                            )}
                                        </div>
                                    </div>
                                ) : null}

                                <div className="space-y-2">
                                    <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                        Audit & Status Timeline
                                    </h3>
                                    <div className="divide-y rounded-lg border text-xs">
                                        {enquiry.status_history.map(
                                            (ev, idx) => (
                                                <div
                                                    key={idx}
                                                    className="flex flex-wrap items-center justify-between gap-2 px-3 py-2"
                                                >
                                                    <div>
                                                        <span className="font-medium">
                                                            {ev.from_status_label
                                                                ? `${ev.from_status_label} → `
                                                                : ''}
                                                            {ev.to_status_label}
                                                        </span>
                                                        {ev.remark ? (
                                                            <span className="ml-2 text-muted-foreground">
                                                                — {ev.remark}
                                                            </span>
                                                        ) : null}
                                                    </div>
                                                    <div className="text-muted-foreground">
                                                        {[
                                                            ev.actor_name,
                                                            formatDisplayDateTime(
                                                                ev.changed_at,
                                                            ),
                                                        ]
                                                            .filter(Boolean)
                                                            .join(' · ')}
                                                    </div>
                                                </div>
                                            ),
                                        )}
                                    </div>
                                </div>

                                {communication ? (
                                    <DocumentCommunicationPanel
                                        communication={communication}
                                    />
                                ) : null}
                            </div>
                        ) : null}
                    </section>
                </div>
            </PageShell>

            {/* Dialogs */}
            {urls.transporters_search && urls.quotation_requests_store ? (
                <RequestQuotationsDialog
                    open={requestQuotationsOpen}
                    onOpenChange={setRequestQuotationsOpen}
                    enquiry={enquiry}
                    searchUrl={urls.transporters_search}
                    storeUrl={urls.quotation_requests_store}
                    commContext={quotation_comm}
                />
            ) : null}

            {urls.quotation_store ? (
                <QuotationDialog
                    open={quotationDialogOpen}
                    onOpenChange={setQuotationDialogOpen}
                    storeUrl={urls.quotation_store}
                    partiesOptionsUrl={urls.parties_options}
                    partiesStoreUrl={urls.parties_store}
                    vehicleTypes={vehicle_types}
                    defaultVehicleTypeId={enquiry.vehicle_type_id}
                    editingQuotation={editingQuotation}
                    prefilledTransporter={prefillTransporter}
                />
            ) : null}

            <FinalizeTransporterDialog
                open={finalizeDialogOpen}
                onOpenChange={setFinalizeDialogOpen}
                enquiry={enquiry}
                quotation={finalizeTargetQuotation}
                isChangingExisting={isChangingTransporter}
            />

            {/* Edit Enquiry Details Modal (§14) */}
            <Dialog open={editDetailsOpen} onOpenChange={setEditDetailsOpen}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Edit Enquiry Details</DialogTitle>
                        <DialogDescription>
                            All edits require an audit remark.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={handleSaveEnquiryEdit}
                        className="space-y-3"
                    >
                        <div className="space-y-1">
                            <Label htmlFor="edit-party-name">
                                Party / Customer Display Name
                            </Label>
                            <Input
                                id="edit-party-name"
                                value={editPartyName}
                                onChange={(e) =>
                                    setEditPartyName(e.target.value)
                                }
                            />
                        </div>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1">
                                <Label htmlFor="edit-vehicle-type">
                                    Vehicle Type
                                </Label>
                                <select
                                    id="edit-vehicle-type"
                                    value={editVehicleTypeId}
                                    onChange={(e) =>
                                        setEditVehicleTypeId(e.target.value)
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                >
                                    {vehicle_types.map((vt) => (
                                        <option key={vt.id} value={vt.id}>
                                            {vt.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="edit-loading-date">
                                    Expected Loading Date
                                </Label>
                                <Input
                                    id="edit-loading-date"
                                    type="date"
                                    value={editLoadingDate}
                                    onChange={(e) =>
                                        setEditLoadingDate(e.target.value)
                                    }
                                />
                            </div>
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="edit-special-reqs">
                                Special Requirements
                            </Label>
                            <textarea
                                id="edit-special-reqs"
                                rows={2}
                                value={editSpecialReqs}
                                onChange={(e) =>
                                    setEditSpecialReqs(e.target.value)
                                }
                                className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="edit-instructions">Remarks</Label>
                            <textarea
                                id="edit-instructions"
                                rows={2}
                                value={editInstructions}
                                onChange={(e) =>
                                    setEditInstructions(e.target.value)
                                }
                                className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="edit-audit-remark">
                                Audit Remark (Required)
                            </Label>
                            <Input
                                id="edit-audit-remark"
                                value={editRemark}
                                onChange={(e) => setEditRemark(e.target.value)}
                                placeholder="Reason for update..."
                                required
                            />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setEditDetailsOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" disabled={!editRemark.trim()}>
                                Save Changes
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Hold / Cancel / Reject Modal (§5) */}
            <Dialog open={statusActionOpen} onOpenChange={setStatusActionOpen}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>Update Enquiry Status</DialogTitle>
                        <DialogDescription>
                            Place the enquiry On Hold or mark Cancelled /
                            Rejected with a mandatory remark.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={handleStatusChange} className="space-y-3">
                        <div className="space-y-1">
                            <Label htmlFor="status-target">New Status</Label>
                            <select
                                id="status-target"
                                value={targetStatus}
                                onChange={(e) =>
                                    setTargetStatus(
                                        e.target.value as
                                            | 'on_hold'
                                            | 'cancelled'
                                            | 'rejected'
                                            | 'new',
                                    )
                                }
                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                            >
                                <option value="on_hold">On Hold</option>
                                <option value="cancelled">Cancelled</option>
                                <option value="rejected">Rejected</option>
                                {enquiry.status === 'on_hold' ? (
                                    <option value="new">
                                        Reopen (Auto-Resolve Status)
                                    </option>
                                ) : null}
                            </select>
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="status-remark">
                                Reason / Remark (Required)
                            </Label>
                            <textarea
                                id="status-remark"
                                rows={2}
                                value={statusRemark}
                                onChange={(e) =>
                                    setStatusRemark(e.target.value)
                                }
                                required
                                className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setStatusActionOpen(false)}
                            >
                                Close
                            </Button>
                            <Button
                                type="submit"
                                disabled={!statusRemark.trim()}
                            >
                                Update Status
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
