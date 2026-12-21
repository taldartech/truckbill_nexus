import InputError from '@/components/input-error';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
import { Label } from '@/components/ui/label';

export type GstPayableByOption = {
    value: string;
    label: string;
};

type Props = {
    applicable: boolean;
    visible?: boolean;
    options: GstPayableByOption[];
    selection: string;
    partyId: string;
    partyOptions?: PartyOption[];
    searchUrl?: string | null;
    errors?: Record<string, string>;
    selectionName?: string;
    partyName?: string;
    idPrefix?: string;
    onSelectionChange: (value: string) => void;
    onPartyChange: (value: string) => void;
    onPartySelected?: (party: PartyOption | null) => void;
};

const fieldClass =
    'flex h-9 w-full min-w-0 rounded-md border border-input bg-background px-3 text-sm';

const PARTY_MASTER_ROLES = [
    'customer',
    'consignor',
    'consignee',
    'transporter',
    'truck_owner',
    'driver',
    'general_vendor',
    'pump_vendor',
];

export function GstPayableByFields({
    applicable,
    visible,
    options,
    selection,
    partyId,
    partyOptions = [],
    searchUrl,
    errors = {},
    selectionName = 'gst_payable_by_selection',
    partyName = 'gst_payable_by_party_id',
    idPrefix = 'gst_payable_by',
    onSelectionChange,
    onPartyChange,
    onPartySelected,
}: Props) {
    if (!(visible ?? applicable)) {
        return null;
    }

    return (
        <div className="space-y-3">
            <div className="space-y-1">
                <Label htmlFor={`${idPrefix}_selection`}>GST Payable By</Label>
                <select
                    id={`${idPrefix}_selection`}
                    name={selectionName}
                    className={fieldClass}
                    value={selection}
                    onChange={(event) => onSelectionChange(event.target.value)}
                >
                    {options.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </select>
                <InputError message={errors[selectionName]} />
            </div>
            {selection === 'other' ? (
                <SearchablePartySelect
                    id={`${idPrefix}_party`}
                    name={partyName}
                    label="GST Payable By Party"
                    required
                    options={partyOptions}
                    searchUrl={searchUrl}
                    roles={PARTY_MASTER_ROLES}
                    role="customer"
                    value={partyId}
                    onValueChange={onPartyChange}
                    onPartyChange={onPartySelected}
                    emptyMessage="No matching parties in this branch."
                    error={errors[partyName]}
                />
            ) : (
                <input type="hidden" name={partyName} value="" />
            )}
        </div>
    );
}

export function gstPayableByLabel(
    selection: string,
    partyName?: string | null,
    options: GstPayableByOption[] = [],
): string {
    if (selection === 'other') {
        return partyName?.trim() || 'Other';
    }

    return (
        options.find((option) => option.value === selection)?.label ??
        'Automatic (Default)'
    );
}
