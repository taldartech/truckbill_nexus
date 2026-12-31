import type { VehicleQuickCreateCatalogues } from '@/components/masters/quick-create-vehicle-sheet';
import type { PartyOption } from '@/components/searchable-party-select';
import type { VehicleSelectOption } from '@/components/searchable-vehicle-select';
import type { PersistedBiltyGoodsRow } from '@/lib/bilty-goods';

export type EnquiryPrimaryAction = {
    key: string;
    label: string;
    href: string;
};

export type EnquiryGoodsItem = {
    id: string;
    position: number;
    goods_type_id: string | null;
    goods_type_name: string | null;
    package_type_id: string | null;
    goods_description: string | null;
    package_count: number | null;
    actual_weight: string | null;
    charged_weight: string | null;
};

export type EnquiryQuotationRevisionItem = {
    id: string;
    revision_number: number;
    remark: string;
    actor_name: string | null;
    revised_at: string;
    previous_quoted_freight: string | null;
    new_quoted_freight: string | null;
};

export type EnquiryQuotationItem = {
    id: string;
    transporter_party_id: string;
    transporter_name: string | null;
    transporter_mobile: string | null;
    transporter_email: string | null;
    quotation_date: string | null;
    quoted_freight: string | null;
    agreed_freight: string | null;
    comparable_total: string | null;
    is_comparable: boolean;
    is_lowest_comparable: boolean;
    comparison_note: string | null;
    rate_basis: string;
    rate_semantics: string | null;
    vehicle_type_id: string | null;
    vehicle_type_name: string | null;
    expected_delivery_duration: string | null;
    extra_charges_amount: string | null;
    remarks: string | null;
    source: string;
    selection_status: string;
    finalized_at: string | null;
    finalized_by_name: string | null;
    revision_count: number;
    revisions: EnquiryQuotationRevisionItem[];
    update_url: string;
    select_url: string;
    finalize_url: string;
    change_transporter_url: string;
};

export type TransporterRequestItem = {
    id: string;
    transporter_party_id: string;
    transporter_name: string;
    transporter_contact: string | null;
    channel: 'whatsapp' | 'sms' | 'email';
    requested_at: string;
    delivery_request_id: string | null;
    delivery_status: string;
    provider_reference: string | null;
    delivery_error: string | null;
    quotation_status: string;
    has_quotation: boolean;
    message_preview: string | null;
    parent_link_id: string | null;
    resend_url: string;
};

export type PendingDetailsRequestItem = {
    id: string;
    transporter_party_id: string;
    transporter_name: string;
    channel: 'whatsapp' | 'sms' | 'email';
    requested_fields: string[];
    requested_at: string;
    delivery_status: string;
    delivery_error: string | null;
    message_preview: string | null;
};

export type EnquiryStatusHistoryItem = {
    from_status: string | null;
    from_status_label: string | null;
    to_status: string;
    to_status_label: string;
    remark: string | null;
    actor_name: string | null;
    changed_at: string | null;
};

export type LinkedBiltySummary = {
    id: string;
    lr_number: string;
    lr_date: string | null;
    status: string;
    freight_total: string | null;
    additional_charges_total: string | null;
    show_url: string;
};

export type LinkedLorryHireSummary = {
    id: string;
    hire_number: string;
    status: string;
    freight_total: string | null;
    tds_percent: string | null;
    tds_amount: string | null;
    net_payable: string | null;
    show_url: string;
};

export type EnquiryWorkspaceData = {
    id: string;
    company_id: string;
    branch_id: string | null;
    enquiry_number: string;
    received_at: string | null;
    source: string;
    source_label: string;
    status: string;
    status_label: string;
    primary_action: EnquiryPrimaryAction;
    enquiry_date: string | null;
    external_reference: string | null;
    party_name: string | null;
    customer_party_id: string | null;
    customer_name: string | null;
    customer_mobile: string | null;
    customer_email: string | null;
    consignor_party_id: string | null;
    consignor_name: string | null;
    consignee_party_id: string | null;
    consignee_name: string | null;
    from_state_id: string | null;
    from_city_id: string | null;
    to_state_id: string | null;
    to_city_id: string | null;
    from_city_name: string | null;
    from_state_name: string | null;
    to_city_name: string | null;
    to_state_name: string | null;
    pickup_location: string | null;
    delivery_location: string | null;
    party_label: string;
    route_label: string;
    pickup_date: string | null;
    goods_type_name: string | null;
    weight_mt: string | null;
    vehicle_type_name: string | null;
    pending_master_resolution: boolean;
    external_customer_name: string | null;
    external_customer_phone: string | null;
    external_customer_email: string | null;
    external_business_name: string | null;
    external_contact_person_name: string | null;
    vehicle_type_id: string | null;
    vehicle_quantity: number;
    expected_loading_date: string | null;
    instructions: string | null;
    special_requirements: string | null;
    goods: EnquiryGoodsItem[];
    assigned_user_id: number | null;
    assigned_user_name: string | null;
    status_history: EnquiryStatusHistoryItem[];
    quotations: EnquiryQuotationItem[];
    transporter_requests: TransporterRequestItem[];
    pending_details_requests: PendingDetailsRequestItem[];
    conversion: {
        id: string;
        workflow_context: string | null;
        converted_at: string;
        lorry_receipt_ids: string[];
        lorry_hire_ids: string[];
        bilties: LinkedBiltySummary[];
        lorry_hires: LinkedLorryHireSummary[];
    } | null;
};

export type LorryHireDraftLine = {
    rate_type?: string | null;
    freight_rate_type?: string | null;
    rate?: string | null;
    freight_rate?: string | null;
    rate_semantics?: string | null;
    actual_weight?: string | null;
    charged_weight?: string | null;
    package_count?: string | number | null;
};

export type BookingDetailsDraft = {
    lr_date: string;
    billing_customer_party_id: string;
    consignor_party_id: string;
    consignee_party_id: string;
    external_gr_number: string;
    client_invoice_number: string;
    vehicle_id: string;
    driver_party_id: string;
    goods: PersistedBiltyGoodsRow[];
    eway_bills: {
        ewb_number: string;
        ewb_date?: string | null;
        valid_until?: string | null;
    }[];
    additional_charges: {
        description: string;
        amount: string;
    }[];
    lorry_hire_goods_lines: LorryHireDraftLine[];
    advance_amount: string;
    tds_override_rate: string;
    tds_override_remark: string;
    lorry_hire_remarks: string;
};

export type BookingReadinessSection = {
    complete?: boolean;
    status: 'Complete' | 'Pending' | 'complete' | 'pending';
    missing_count?: number;
    missing_labels?: string[];
    missing?: string[];
};

export type BookingMissingFieldItem = {
    key: string;
    label: string;
    section: string;
    transporter_requestable: boolean;
};

export type BookingReadinessState = {
    ready_for_conversion?: boolean;
    is_ready?: boolean;
    sections: {
        customer_and_goods: BookingReadinessSection;
        vehicle_and_driver: BookingReadinessSection;
        bilty_freight: BookingReadinessSection;
        lorry_hire_freight?: BookingReadinessSection;
    };
    missing_fields: Array<BookingMissingFieldItem | string>;
    suggested_transporter_request_fields?: string[];
    requestable_pending_fields?: { key: string; label: string }[];
};

export type BookingDetailsPayload = {
    visible?: boolean;
    finalized_quotation_id?: string;
    finalized_quotation: {
        id: string;
        transporter_party_id: string;
        transporter_name: string | null;
        quoted_freight: string | null;
        agreed_freight: string | null;
        rate_basis: string;
        rate_semantics: string | null;
        expected_delivery_duration: string | null;
    } | null;
    finalized_transporter?: {
        id: string;
        name: string;
        mobile?: string | null;
        email?: string | null;
    } | null;
    payee: {
        type?: 'agency';
        party_id?: string | null;
        name?: string | null;
        intended_payee_type?: 'agency';
        intended_payee_party_id?: string | null;
        payee_name?: string | null;
    } | null;
    tds_preview: {
        tds_percent: string;
        basis: string;
        exemption_applied: boolean;
    } | null;
    draft: BookingDetailsDraft | null;
    readiness: BookingReadinessState | null;
    requires_lorry_hire?: boolean;
    requestable_fields?: { key: string; label: string }[];
    financial_summary: {
        visible: boolean;
        customer_freight?: string | null;
        customer_freight_total?: string | null;
        additional_charges?: string | null;
        additional_charges_total?: string | null;
        total_customer_receivable?: string | null;
        transporter_freight?: string | null;
        transporter_freight_total?: string | null;
        hire_charges_total?: string | null;
        estimated_gross_profit: string | null;
        tds_percent: string | null;
        tds_amount?: string | null;
        estimated_tds_amount?: string | null;
        net_transporter_payable?: string | null;
    } | null;
};

export type ChannelEligibility = {
    has_contact: boolean;
    consented: boolean;
};

export type TransporterSearchOption = {
    id: string;
    name: string;
    short_name: string | null;
    contact_number: string | null;
    email: string | null;
    city: string | null;
    state: string | null;
    channels: {
        whatsapp: ChannelEligibility;
        sms: ChannelEligibility;
        email: ChannelEligibility;
    };
};

export type CommunicationTemplateOption = {
    id: string;
    channel: 'whatsapp' | 'sms' | 'email';
    name: string;
    subject: string | null;
    body: string;
};

export type ChannelAvailabilityInfo = {
    available: boolean;
    reason?: string | null;
};

export type QuotationCommContext = {
    variables: Record<string, string>;
    templates: CommunicationTemplateOption[];
    pending_details_templates: CommunicationTemplateOption[];
    channel_availability: {
        whatsapp: ChannelAvailabilityInfo;
        sms: ChannelAvailabilityInfo;
        email: ChannelAvailabilityInfo;
    };
    pending_details_channel_availability: {
        whatsapp: ChannelAvailabilityInfo;
        sms: ChannelAvailabilityInfo;
        email: ChannelAvailabilityInfo;
    };
    available_credits: {
        whatsapp: number;
        sms: number;
        email: number;
    };
};

export type WorkspaceCapabilities = {
    assign: boolean;
    edit: boolean;
    request_quotations: boolean;
    record_quotations: boolean;
    edit_quotations: boolean;
    finalize_transporter: boolean;
    request_booking_details: boolean;
    convert: boolean;
    create_bilty: boolean;
    create_lorry_hire: boolean;
    broker_entitled: boolean;
    view_freight: boolean;
    override_tds: boolean;
};

export type NamedMasterOption = {
    id: string;
    name: string;
    hsn_code?: string | null;
};

export type WorkspaceMasterData = {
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
    urls: Record<string, string | null | undefined>;
};

export function renderCommunicationTemplate(
    template: string,
    variables: Record<string, string>,
): string {
    return template.replace(
        /\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/g,
        (_, key: string) => {
            return variables[key] ?? '';
        },
    );
}
