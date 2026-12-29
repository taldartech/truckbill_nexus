import { Building2, Landmark, MapPin } from 'lucide-react';
import { ChangeComparisonTable } from '@/components/form-confirmation/change-comparison-table';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationSection,
} from '@/components/form-confirmation/confirmation-layout';
import { diffScalarFields } from '@/components/form-confirmation/diff';
import type { ScalarFieldDef } from '@/components/form-confirmation/diff';
import type { ChangeReview } from '@/components/form-confirmation/types';

export type BillingProfileReviewValues = {
    legal_name: string;
    pan: string;
    gstin: string;
    contact_number: string;
    email: string;
    website: string;
    registered_address: string;
    state_name: string;
    city: string;
    pin_code: string;
    bank_name: string;
    bank_account_name: string;
    bank_account_number: string;
    bank_ifsc: string;
    notes_terms: string;
    print_invoice_terms: boolean;
    logo: string;
};

type FieldGroup = {
    title: string;
    fields: ScalarFieldDef<BillingProfileReviewValues>[];
};

const FIELD_GROUPS: FieldGroup[] = [
    {
        title: 'Identity',
        fields: [
            { key: 'legal_name', label: 'Company Name' },
            { key: 'pan', label: 'PAN' },
            { key: 'gstin', label: 'GSTIN' },
            { key: 'contact_number', label: 'Contact Number' },
            { key: 'email', label: 'Email' },
            { key: 'website', label: 'Website' },
            { key: 'logo', label: 'Company Logo' },
        ],
    },
    {
        title: 'Address',
        fields: [
            { key: 'registered_address', label: 'Registered Address' },
            { key: 'state_name', label: 'State' },
            { key: 'city', label: 'City' },
            { key: 'pin_code', label: 'PIN Code' },
        ],
    },
    {
        title: 'Bank & Invoice Terms',
        fields: [
            { key: 'bank_name', label: 'Bank Name' },
            { key: 'bank_account_name', label: 'Account Holder Name' },
            { key: 'bank_account_number', label: 'Account Number' },
            { key: 'bank_ifsc', label: 'IFSC Code' },
            { key: 'notes_terms', label: 'Notes / Terms' },
            {
                key: 'print_invoice_terms',
                label: 'Print Terms & Conditions',
            },
        ],
    },
];

export function billingProfileChanges(
    original: BillingProfileReviewValues,
    draft: BillingProfileReviewValues,
): ChangeReview[] {
    return FIELD_GROUPS.flatMap((group) =>
        diffScalarFields(original, draft, group.fields).map((change) => ({
            ...change,
            group: group.title,
        })),
    );
}

const orDash = (value: string): string => value.trim() || '—';

function CreateContent({ values }: { values: BillingProfileReviewValues }) {
    return (
        <>
            <ConfirmationSection
                title="Identity"
                icon={Building2}
                tone="business"
            >
                <ConfirmationInfoGrid
                    columns={3}
                    items={[
                        {
                            label: 'Company Name',
                            value: values.legal_name,
                            span: 'full',
                        },
                        { label: 'PAN', value: values.pan },
                        {
                            label: 'GSTIN',
                            value: values.gstin.trim() || 'Unregistered',
                        },
                        { label: 'Company Logo', value: orDash(values.logo) },
                        {
                            label: 'Contact Number',
                            value: values.contact_number,
                        },
                        { label: 'Email', value: values.email },
                        { label: 'Website', value: orDash(values.website) },
                    ]}
                />
            </ConfirmationSection>
            <div className="grid gap-3 lg:grid-cols-2">
                <ConfirmationSection title="Address" icon={MapPin} tone="route">
                    <ConfirmationInfoGrid
                        columns={2}
                        items={[
                            {
                                label: 'Registered Address',
                                value: values.registered_address,
                                span: 'full',
                            },
                            {
                                label: 'City / State',
                                value: [values.city, values.state_name]
                                    .filter(Boolean)
                                    .join(', '),
                            },
                            { label: 'PIN Code', value: values.pin_code },
                        ]}
                    />
                </ConfirmationSection>
                <ConfirmationSection title="Bank" icon={Landmark}>
                    <ConfirmationInfoGrid
                        columns={2}
                        items={[
                            {
                                label: 'Bank Name',
                                value: orDash(values.bank_name),
                            },
                            {
                                label: 'Account Holder',
                                value: orDash(values.bank_account_name),
                            },
                            {
                                label: 'Account Number',
                                value: orDash(values.bank_account_number),
                            },
                            {
                                label: 'IFSC Code',
                                value: orDash(values.bank_ifsc),
                            },
                        ]}
                    />
                </ConfirmationSection>
            </div>
            {values.notes_terms.trim() !== '' ? (
                <ConfirmationInfoGrid
                    columns={1}
                    items={[
                        { label: 'Notes / Terms', value: values.notes_terms },
                    ]}
                />
            ) : null}
        </>
    );
}

/** Billing Profile create review and grouped edit comparison with a mandatory edit remark. */
export function BillingProfileConfirmationDialog({
    open,
    onOpenChange,
    mode,
    values,
    changes,
    processing,
    errors,
    remarkError,
    onConfirm,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    mode: 'create' | 'edit';
    values: BillingProfileReviewValues;
    changes: ChangeReview[];
    processing: boolean;
    errors: string[];
    remarkError?: string;
    onConfirm: (remark?: string) => void;
}) {
    const isEdit = mode === 'edit';

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={onOpenChange}
            tone={isEdit ? 'update' : 'create'}
            size="large"
            title={
                isEdit
                    ? 'Confirm Billing Profile Update'
                    : 'Confirm New Billing Profile'
            }
            description={
                isEdit
                    ? values.legal_name
                    : 'Review the profile before creating it. Back to Edit keeps every entered value.'
            }
            processing={processing}
            error={
                errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Billing Profile"
                        errors={errors}
                    />
                ) : undefined
            }
            reason={
                isEdit
                    ? {
                          label: 'Edit Remark',
                          placeholder:
                              'Reason for updating this Billing Profile',
                          error: remarkError,
                      }
                    : undefined
            }
            onConfirm={onConfirm}
        >
            {isEdit ? (
                <>
                    {changes.length > 0 ? (
                        <ChangeComparisonTable changes={changes} />
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            No field changes detected.
                        </p>
                    )}
                    <ConfirmationNotice
                        tone="info"
                        items={[
                            'Historical approved invoices keep their original Billing Profile snapshot.',
                        ]}
                        testId="confirmation-consequences"
                    />
                </>
            ) : (
                <CreateContent values={values} />
            )}
        </ConfirmationDialog>
    );
}
