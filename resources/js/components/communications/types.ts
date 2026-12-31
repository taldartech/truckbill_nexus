/** WhatsApp has its own dialog because Meta only allows approved templates. */
export type CommunicationChannel = 'email' | 'sms';

export type ChannelAvailabilityEntry = {
    available: boolean;
    provider_key: string;
    is_sandbox: boolean;
    reason: string | null;
};

export type EligibleDocumentRecipient = {
    role: string;
    label: string;
    name: string;
    email: string | null;
    mobile: string | null;
    consent_subject_type: string;
    consent_subject_id: string;
    consents: Record<CommunicationChannel, boolean>;
};

export type CommunicationTemplateOption = {
    id: string;
    event_code: string;
    channel: string;
    language: string;
    name: string;
    subject: string | null;
    body: string;
    version: number;
};

export type DocumentCommunicationHistoryRow = {
    id: string;
    event_code: string;
    channel: string;
    recipient: string;
    initiated_by: string;
    created_at: string | null;
    template_name: string;
    template_language: string;
    template_version: number | null;
    provider_reference: string | null;
    status: string;
    status_label: string;
    failure_reason: string | null;
    credit_micros: number;
    credit_state: string;
    can_retry: boolean;
    retry_url: string | null;
};

export type DocumentCommunicationSummary = {
    can_share: boolean;
    document_label: string;
    event_code: string;
    subject_type: string;
    subject_id: string;
    share_url: string;
    consent_url: string;
    channel_availability: Record<
        CommunicationChannel,
        ChannelAvailabilityEntry
    >;
    available_credits: Record<CommunicationChannel, number>;
    eligible_recipients: EligibleDocumentRecipient[];
    templates: CommunicationTemplateOption[];
    history: DocumentCommunicationHistoryRow[];
};
